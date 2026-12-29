<?php

namespace App\Models;

use App\Support\ReservedSegments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class EaCategory extends Model
{
    /** Slug of the homepage's "Best selling tools". Its tools and their order are chosen in this admin only. */
    public const BEST_SELLING = 'best-selling';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $c) => ReservedSegments::assertAllowed($c->slug, $c->path));
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** Categories the public site may show: active, and Best Selling only once it has a published tool. */
    public function scopeListed(Builder $query): void
    {
        $query->where('is_active', true)->where(fn ($q) => $q->where('slug', '!=', self::BEST_SELLING)
            ->orWhereHas('products', fn ($p) => $p->where('is_active', true)));
    }

    public function products()
    {
        return $this->belongsToMany(Product::class)->withPivot('position');
    }
}
