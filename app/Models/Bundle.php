<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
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

    /** The only place visibility changes (used by the Filament actions). Admin-only, enforced here and not in the UI. */
    public function setPublished(bool $published, ?User $by): void
    {
        if (! $by?->is_admin) {
            throw new AuthorizationException('Only admins can publish or unpublish.');
        }
        $this->update(['is_published' => $published]);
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
