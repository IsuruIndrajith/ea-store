<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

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

    /** One-shot flag: only changeSku() may change a locked SKU. */
    private bool $allowSkuChange = false;

    /** Labels of required fields that are empty (null or whitespace), in publish-gate order. */
    public function missingForPublish(): array
    {
        $required = ['meta_title' => 'SEO title', 'meta_description' => 'Meta description', 'slug' => 'Slug'];
        if (config('sku.required_for_publish')) {
            $required['sku'] = 'EA ID (SKU)';
        }

        return collect($required)->filter(fn ($label, $f) => trim((string) $this->{$f}) === '')->values()->all();
    }

    /** Trim + uppercase; empty becomes null. */
    protected function sku(): Attribute
    {
        return Attribute::set(fn ($v) => ($v = strtoupper(trim((string) $v))) === '' ? null : $v);
    }

    public static function skuPattern(): string
    {
        $pad = (int) config('sku.pad');
        $max = max($pad + 1, (int) config('sku.max_digits'));

        return '/^'.preg_quote(config('sku.prefix'), '/').'(\d{'.$pad.'}|[1-9]\d{'.$pad.','.($max - 1).'})$/';
    }

    public static function formatSku(int $n): string
    {
        if (strlen((string) $n) > max((int) config('sku.pad'), (int) config('sku.max_digits'))) {
            throw new \DomainException('No more EA IDs are available: the maximum of '.config('sku.max_digits').' digits is reached.');
        }

        return config('sku.prefix').str_pad((string) $n, (int) config('sku.pad'), '0', STR_PAD_LEFT);
    }

    /** Highest number among SKUs in the current format, plus 1 (1 when there are none). Gaps are not filled. */
    public static function nextSkuNumber(): int
    {
        $prefix = config('sku.prefix');
        $max = self::where('sku', 'like', $prefix.'%')->pluck('sku')
            ->filter(fn ($s) => preg_match(self::skuPattern(), $s))
            ->map(fn ($s) => (int) substr($s, strlen($prefix)))->max();

        return ($max ?? 0) + 1;
    }

    public static function nextSku(): string
    {
        return self::formatSku(self::nextSkuNumber());
    }

    /** Validation closure for forms: format + unique, on the normalized value. */
    public static function skuRule(?int $ignoreId = null): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($ignoreId) {
            $v = strtoupper(trim((string) $value));
            if ($v === '') {
                return;
            }
            if (! preg_match(self::skuPattern(), $v)) {
                $fail('Use the format '.self::formatSku(1).'.');
            } elseif (self::where('sku', $v)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
                $fail('This EA ID is already used by another EA.');
            }
        };
    }

    /** Same "was public" rule as the slug redirect: published_at set or status published (legacy rows may lack published_at). */
    public function wasPublic(bool $original = false): bool
    {
        $get = fn ($k) => $original ? $this->getOriginal($k) : $this->{$k};

        return $get('published_at') !== null || $get('status') === self::PUBLISHED;
    }

    /** Locked = was public and has a SKU. A legacy public EA without one can still get one. */
    public function skuLocked(): bool
    {
        return $this->exists && $this->wasPublic(true) && trim((string) $this->getOriginal('sku')) !== '';
    }

    /** The explicit "Change EA ID" override path. */
    public function changeSku(string $new, ?User $by): void
    {
        $new = strtoupper(trim($new));
        $v = Validator::make(['sku' => $new], ['sku' => ['required', self::skuRule($this->id)]]);
        if ($v->fails()) {
            throw new \InvalidArgumentException($v->errors()->first('sku'));
        }
        $old = $this->sku;
        if ($new === $old) {
            return;
        }
        $this->allowSkuChange = true;
        try {
            $this->update(['sku' => $new]);
        } finally {
            $this->allowSkuChange = false;
        }
        Log::warning('product sku changed after publish', ['product_id' => $this->id, 'old' => $old, 'new' => $this->sku, 'user_id' => $by?->id]);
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
            if ($p->isDirty('sku') && $p->skuLocked() && ! $p->allowSkuChange) {
                throw new \DomainException('The EA ID is locked because this EA has been published. Use "Change EA ID".');
            }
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
