<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Regenerated hub content for a LIVE Product or SetReview, held beside it until an admin publishes it.
 * data = editor working copy; generated = last payload; edited_fields = keys the editor changed;
 * regenerated_fields = edited keys for which a newer generated text exists. Max one pending per draftable.
 */
class ContentDraft extends Model
{
    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const DISCARDED = 'discarded';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['generated' => 'array', 'data' => 'array', 'edited_fields' => 'array', 'regenerated_fields' => 'array'];
    }

    public function draftable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function pendingFor(Model $m): ?self
    {
        return self::where('draftable_type', $m->getMorphClass())->where('draftable_id', $m->getKey())->where('status', self::PENDING)->first();
    }

    /** JSON column holding the long content and its key prefix. */
    private static function jsonColumn(Model $m): string
    {
        return $m instanceof Product ? 'extended' : 'content';
    }

    /**
     * Payload -> flat field map. Never taken: slug (kept as slug_suggestion), sku, checkout IDs, categories,
     * taxonomy, images, thumbnail, og_image.
     */
    public static function extract(Model $m, array $p): array
    {
        $keys = $m instanceof Product
            ? ['meta_title', 'meta_description', 'short_description', 'description', 'features']
            : ['h1', 'meta_title', 'meta_description', 'focus_keyword'];
        $out = [];
        foreach ($keys as $k) {
            array_key_exists($k, $p) && $out[$k] = $p[$k];
        }
        if (! empty($p['slug'])) {
            $out['slug_suggestion'] = $p['slug'];
        }
        $col = self::jsonColumn($m);
        foreach ((array) ($p[$col] ?? []) as $k => $v) {
            $k !== 'images' && $out["$col.$k"] = $v;
        }

        return $out;
    }

    /** Store (or merge into) the pending draft. Edited fields keep the editor's value and are flagged when newer text arrives. */
    public static function receive(Model $m, ?string $externalId, array $payload): self
    {
        $gen = self::extract($m, $payload);

        return DB::transaction(function () use ($m, $externalId, $gen) {
            $d = self::pendingFor($m) ?? new self(['draftable_type' => $m->getMorphClass(), 'draftable_id' => $m->getKey(), 'status' => self::PENDING, 'data' => [], 'edited_fields' => [], 'regenerated_fields' => []]);
            $edited = $d->edited_fields ?? [];
            $data = $d->data ?? [];
            $regen = $d->regenerated_fields ?? [];
            foreach ($gen as $k => $v) {
                if (in_array($k, $edited, true)) {
                    $v !== ($d->generated[$k] ?? null) && $regen[] = $k;
                } else {
                    $data[$k] = $v;
                }
            }
            $d->fill(['external_id' => $externalId, 'generated' => $gen, 'data' => $data, 'regenerated_fields' => array_values(array_unique($regen))])->save();
            Log::info('content draft received', ['draft_id' => $d->id, 'type' => $d->draftable_type, 'id' => $d->draftable_id, 'external_id' => $externalId, 'regenerated_over_edits' => $regen]);

            return $d;
        });
    }

    /** Merge data into the live row (locked fields skipped unless the editor edited them in the draft), run the gate, save, mark published. */
    public function publish(): void
    {
        $live = $this->draftable;
        $col = self::jsonColumn($live);
        $locked = $live->locked_fields ?? [];
        $edited = $this->edited_fields ?? [];
        $upd = [];
        $json = $live->{$col} ?? [];
        foreach ($this->data ?? [] as $k => $v) {
            if ($k === 'slug_suggestion' || (in_array($k, $locked, true) && ! in_array($k, $edited, true))) {
                continue;
            }
            str_starts_with($k, "$col.") ? $json[substr($k, strlen($col) + 1)] = $v : $upd[$k] = $v;
        }
        $upd[$col] = $json ?: null;

        $slug = $this->data['slug_suggestion'] ?? null;
        if ($slug && $slug !== $live->slug && in_array('slug_suggestion', $edited, true) && ($live instanceof Product || $live->published_at === null)) {
            if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || $live::where('slug', $slug)->whereKeyNot($live->id)->exists()) {
                throw new \DomainException("The suggested slug \"$slug\" is invalid or already used.");
            }
            $upd['slug'] = $slug;
        }

        $live->fill($upd);
        if ($missing = $live->missingForPublish()) {
            throw new \DomainException('Cannot publish draft. Missing: '.implode(', ', $missing).'.');
        }
        DB::transaction(function () use ($live) {
            $live->save();
            $live->touch(); // sitemap lastmod follows updated_at even when only equal values were saved
            $this->update(['status' => self::PUBLISHED]);
        });
        Log::info('content draft published', ['draft_id' => $this->id, 'type' => $this->draftable_type, 'id' => $live->id]);
    }

    public function discard(): void
    {
        $this->update(['status' => self::DISCARDED]);
        Log::info('content draft discarded', ['draft_id' => $this->id]);
    }
}
