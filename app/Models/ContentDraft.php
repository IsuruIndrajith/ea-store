<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Regenerated hub content for a LIVE Product or SetReview, held beside it until an admin publishes it.
 * data = editor working copy; generated = last payload. Every key ea-hub sends replaces data. Max one pending per draftable.
 */
class ContentDraft extends Model
{
    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const DISCARDED = 'discarded';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['generated' => 'array', 'data' => 'array'];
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
     * taxonomy, product images, thumbnail, og_image. Set-review content.images is kept.
     */
    public static function extract(Model $m, array $p): array
    {
        $keys = $m instanceof Product
            ? ['meta_title', 'meta_description', 'short_description', 'description', 'features', 'version']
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
            ($k !== 'images' || $col === 'content') && ! ($col === 'content' && $k === 'editor_images') && $out["$col.$k"] = $v; // editor_images is editor-owned
        }
        // The live form prefers the top-level column over extended.short_description: keep both in step.
        if ($m instanceof Product && ! array_key_exists('short_description', $out) && array_key_exists('extended.short_description', $out)) {
            $out['short_description'] = $out['extended.short_description'];
        }

        return $out;
    }

    /** Store (or merge into) the pending draft. Every key ea-hub sends replaces the draft value, locked or edited; keys not sent stay. */
    public static function receive(Model $m, ?string $externalId, array $payload): self
    {
        $gen = self::extract($m, $payload);

        return DB::transaction(function () use ($m, $externalId, $gen) {
            $m->newQuery()->whereKey($m->getKey())->lockForUpdate()->first(); // serialises concurrent syncs: one pending draft per row
            $d = self::pendingFor($m) ?? new self(['draftable_type' => $m->getMorphClass(), 'draftable_id' => $m->getKey(), 'status' => self::PENDING, 'data' => []]);
            $d->fill(['external_id' => $externalId, 'generated' => $gen, 'data' => array_replace($d->data ?? [], $gen)])->save();
            Log::info('content draft received', ['draft_id' => $d->id, 'type' => $d->draftable_type, 'id' => $d->draftable_id, 'external_id' => $externalId]);

            return $d;
        });
    }

    /** Top-level columns the draft form may carry (slug travels as slug_suggestion). Everything else is dropped. */
    private function editableColumns(Model $m): array
    {
        return $m instanceof Product
            ? ['meta_title', 'meta_description', 'short_description', 'description', 'features', 'version', 'thumbnail_url', 'og_image', 'robots']
            : ['h1', 'meta_title', 'meta_description', 'focus_keyword', 'thumbnail_url', 'og_image', 'robots'];
    }

    /** Fill $m from the draft data (slug travels separately). */
    private function fillFromData(Model $m): void
    {
        $col = self::jsonColumn($m);
        $upd = [];
        $json = $m->{$col} ?? [];
        foreach ($this->data ?? [] as $k => $v) {
            if ($k === 'slug_suggestion') {
                continue;
            }
            str_starts_with($k, "$col.") ? $json[substr($k, strlen($col) + 1)] = $v : $upd[$k] = $v;
        }
        $upd[$col] = $json ?: null;
        $m->forceFill($upd);
    }

    /** Unsaved copy of the live row with the draft applied: what the edit-draft form shows. */
    public function shadow(): Model
    {
        $m = clone $this->draftable;
        $this->fillFromData($m);
        $m->slug = $this->data['slug_suggestion'] ?? $m->slug;

        return $m;
    }

    /** Store the live edit form's output (page-level $data after packing) into the draft. */
    public function saveFromForm(array $form): void
    {
        $live = $this->draftable;
        $col = self::jsonColumn($live);
        $data = $this->data ?? [];
        foreach ($this->editableColumns($live) as $k) {
            array_key_exists($k, $form) && $data[$k] = $form[$k];
        }
        array_key_exists('slug', $form) && $data['slug_suggestion'] = $form['slug'];
        foreach ((array) ($form[$col] ?? []) as $k => $v) {
            $data["$col.$k"] = $v;
        }
        $this->update(['data' => $data]);
    }

    /** Merge data into the live row (slug only if the editor changed the suggestion), run the gate, save, mark published. */
    public function publish(): void
    {
        $live = $this->draftable;
        $this->fillFromData($live);

        $slug = $this->data['slug_suggestion'] ?? null;
        if ($slug && $slug !== $live->slug && $slug !== ($this->generated['slug_suggestion'] ?? null) && ($live instanceof Product || $live->published_at === null)) {
            if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || $live::where('slug', $slug)->whereKeyNot($live->id)->exists()) {
                throw new \DomainException("The suggested slug \"$slug\" is invalid or already used.");
            }
            $live->slug = $slug;
        }

        $live->prepareForPublish();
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
