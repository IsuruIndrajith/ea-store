<?php

namespace App\Models;

use App\Models\Concerns\HasPublishWorkflow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SetReview extends Model
{
    use HasPublishWorkflow;

    protected $guarded = [];

    protected function publicFlagColumn(): string
    {
        return 'is_published';
    }

    protected function publishRequirements(): array
    {
        return [
            'SEO title' => 'meta_title',
            'Meta description' => 'meta_description',
            'Slug' => 'slug',
            'Page heading (H1)' => 'h1',
            'Linked product' => fn (self $s) => $s->product_id === null,
            'Linked product not published' => fn (self $s) => $s->product_id !== null
                && $s->product()->value('status') !== Product::PUBLISHED,
            'Risk disclaimer' => 'content.risk_disclaimer',
        ];
    }

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'is_published' => 'boolean',
            'locked_fields' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
