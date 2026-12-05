<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    public const DRAFT = 'draft';

    public const IN_REVIEW = 'in_review';

    public const PUBLISHED = 'published';

    /** Allowed moves. Draft can never jump straight to published. */
    public const TRANSITIONS = [
        self::DRAFT => [self::IN_REVIEW],
        self::IN_REVIEW => [self::DRAFT, self::PUBLISHED],
        self::PUBLISHED => [self::DRAFT],
    ];

    protected $guarded = [];

    /** Labels of required fields that are empty (null or whitespace), in publish-gate order. */
    public function missingForPublish(): array
    {
        return collect(['meta_title' => 'SEO title', 'meta_description' => 'Meta description', 'slug' => 'Slug'])
            ->filter(fn ($label, $f) => trim((string) $this->{$f}) === '')->values()->all();
    }

    /** First unused slug of the form base-2, base-3 ... */
    public static function freeSlug(string $base): string
    {
        for ($i = 2; self::where('slug', $base.'-'.$i)->exists(); $i++);

        return $base.'-'.$i;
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
        if ($to === self::PUBLISHED && ($missing = $this->missingForPublish())) {
            throw new \DomainException('Cannot publish. Missing: '.implode(', ', $missing).'.');
        }
        $this->update(['status' => $to]);
    }

    protected static function booted(): void
    {
        static::saving(function (Product $p) {
            // is_active is derived from status. On an existing row a direct is_active write is ignored (status is the
            // single source, changed only by transitionTo). A new row without a status keeps the legacy mapping for factories.
            if (! $p->exists && ! $p->isDirty('status') && $p->isDirty('is_active')) {
                $p->status = $p->is_active ? self::PUBLISHED : self::DRAFT;
            }
            $p->status ??= self::DRAFT;
            $p->is_active = $p->status === self::PUBLISHED;

            // Store-owned: set once when the product first goes live; the hub sync never sends it.
            if ($p->is_active && $p->published_at === null && ($p->isDirty('is_active') || ! $p->exists)) {
                $p->published_at = now();
            }
        });

        // Every path (editor, command, sync) goes through here: a slug change on a product that has been live
        // keeps the old URL working (301; published_at can be NULL on legacy rows, so status counts too) and keeps the set review linked.
        // A live product always wins over an old redirect from the same path.
        static::created(fn (Product $p) => Redirect::where('from_path', '/product/'.$p->slug)->delete());
        static::updated(function (Product $p) {
            if ($p->wasChanged('slug')) {
                Redirect::where('from_path', '/product/'.$p->slug)->delete();
            }
            if ($p->wasChanged('slug') && ($p->published_at !== null || $p->status === self::PUBLISHED || $p->getOriginal('status') === self::PUBLISHED)) {
                Redirect::productMoved($p->getOriginal('slug'), $p->slug);
            }
            if ($p->wasChanged('slug')) {
                SetReview::where('product_slug', $p->getOriginal('slug'))->update(['product_slug' => $p->slug]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'growth' => 'float',
            'drawdown' => 'float',
            'rating' => 'float',
            'features' => 'array',
            'extended' => 'array',
            'set_review_data' => 'array',
            'locked_fields' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function eaCategories()
    {
        return $this->belongsToMany(EaCategory::class);
    }

    public function currencyPairs()
    {
        return $this->belongsToMany(CurrencyPair::class);
    }

    public function setReview()
    {
        return $this->hasOne(SetReview::class, 'product_slug', 'slug');
    }

    public function clicks()
    {
        return $this->hasMany(CheckoutClick::class);
    }
}
