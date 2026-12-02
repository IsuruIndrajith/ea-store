<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Bundle extends Model
{
    public const LOCKABLE = ['short_description', 'long_description', 'image_url', 'meta_title', 'meta_description',
        'checkout_product_id', 'checkout_variation_id', 'items', 'plans'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'locked_fields' => 'array', 'plans' => 'array', 'skipped_items' => 'array'];
    }

    public function products()
    {
        return $this->belongsToMany(Product::class)->withPivot('position')->orderByPivot('position');
    }

    /** Variation ID used for the default checkout link: first plan, else the bundle's own. */
    public function defaultVariationId(): ?string
    {
        return ($this->plans[0]['variation_id'] ?? null) ?: $this->checkout_variation_id;
    }
}
