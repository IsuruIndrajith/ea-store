<?php

namespace App\Models\Concerns;

use App\Models\ContentDraft;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Draft -> in_review -> published workflow shared by Product and SetReview.
 * The using model needs columns status, published_at, locked_fields and a public boolean flag column.
 */
trait HasPublishWorkflow
{
    public const DRAFT = 'draft';

    public const IN_REVIEW = 'in_review';

    public const PUBLISHED = 'published';

    /** Allowed moves. Draft -> published is guarded by the publish gate (missing SEO fields block it). in_review is legacy: treated as draft. */
    public const TRANSITIONS = [
        self::DRAFT => [self::PUBLISHED],
        self::IN_REVIEW => [self::DRAFT, self::PUBLISHED],
        self::PUBLISHED => [self::DRAFT],
    ];

    /** The legacy boolean column that mirrors status === published. */
    abstract protected function publicFlagColumn(): string;

    /** @return array<string, string|\Closure> label => field name (must be non-blank) or closure returning true when missing; in gate order */
    abstract protected function publishRequirements(): array;

    /** Labels of required fields that are empty (null or whitespace), in publish-gate order. */
    public function missingForPublish(): array
    {
        return collect($this->publishRequirements())
            ->filter(fn ($r) => $r instanceof \Closure ? $r($this) : trim((string) data_get($this, $r)) === '')
            ->keys()->all();
    }

    /** Fill what the store can work out itself, just before the publish gate. */
    public function prepareForPublish(): void {}

    /** True when a picture in $column could not be copied and still points to ea-hub, where visitors cannot load it. */
    protected function hasHubPicture(string $column): bool
    {
        $hub = rtrim((string) config('services.hub.url'), '/');

        return $hub !== '' && str_contains((string) json_encode($this->{$column}, JSON_UNESCAPED_SLASHES), $hub.'/storage/');
    }

    /** The only place status changes. Admin-only, enforced here and not in the UI. */
    public function transitionTo(string $to, ?User $by): void
    {
        if (! $by?->is_admin) {
            throw new AuthorizationException('Only admins can change the status.');
        }
        if (! in_array($to, self::TRANSITIONS[$this->status] ?? [], true)) {
            throw new \DomainException("Cannot move from {$this->status} to {$to}.");
        }
        if ($to === self::PUBLISHED) {
            $this->prepareForPublish();
            if ($missing = $this->missingForPublish()) {
                throw new \DomainException('Cannot publish. Missing: '.implode(', ', $missing).'.');
            }
        }
        $this->update(['status' => $to]);
    }

    protected static function bootHasPublishWorkflow(): void
    {
        // A row that leaves published makes its pending regenerated draft stale: discard it.
        static::updated(function ($m) { // returns nothing: a false return would cancel the other updated listeners
            if ($m->wasChanged('status') && $m->getOriginal('status') === self::PUBLISHED) {
                ContentDraft::pendingFor($m)?->discard();
            }
        });

        static::saving(function ($m) {
            // The flag is derived from status. On an existing row a direct flag write is ignored (status is the
            // single source, changed only by transitionTo). A new row without a status keeps the legacy mapping for factories.
            $flag = $m->publicFlagColumn();
            if (! $m->exists && ! $m->isDirty('status') && $m->isDirty($flag)) {
                $m->status = $m->{$flag} ? self::PUBLISHED : self::DRAFT;
            }
            $m->status ??= self::DRAFT;
            $m->{$flag} = $m->status === self::PUBLISHED;

            // Store-owned: set once when the row first goes live; the hub sync never sends it.
            if ($m->{$flag} && $m->published_at === null && ($m->isDirty($flag) || ! $m->exists)) {
                $m->published_at = now();
            }
        });
    }
}
