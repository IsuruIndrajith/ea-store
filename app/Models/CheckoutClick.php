<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckoutClick extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'clicked_at', 'medium', 'referrer_path'];

    protected function casts(): array
    {
        return ['clicked_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
