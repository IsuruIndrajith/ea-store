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
            'Working copy of every picture (one still points to ea-hub: replace it)' => fn (self $s) => $s->hasHubPicture('content'),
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

    /** Attach to a product. A live review without a product was never properly published: it goes to draft and its slug is editable again. */
    public function linkTo(Product $p): void
    {
        $this->fill(['product_id' => $p->id, 'product_slug' => $p->slug]);
        if ($this->status === self::PUBLISHED) {
            $this->fill(['status' => self::DRAFT, 'published_at' => null]);
        }
        $this->save();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
