<?php

namespace App\Models;

use App\Support\ReservedSegments;
use Illuminate\Database\Eloquent\Model;

class CurrencyPair extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $p) => ReservedSegments::assertAllowed($p->slug));
    }

    public function products()
    {
        return $this->belongsToMany(Product::class);
    }
}
