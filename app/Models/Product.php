<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // Store-owned: set once when the product first goes live; the hub sync never sends it.
        static::saving(function (Product $p) {
            if ($p->is_active && $p->published_at === null && ($p->isDirty('is_active') || ! $p->exists)) {
                $p->published_at = now();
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
