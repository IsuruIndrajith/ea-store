<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Console\Command;

/** Data step for the set review workflow: a live set review with no product is linked to its product and taken off the site. */
class LinkPublishedOrphanSetReviews extends Command
{
    protected $signature = 'set-reviews:link-published-orphans {--dry-run : List what would change and write nothing}';

    protected $description = 'Link published set reviews that have no product to the product with the same slug, and set them to draft';

    public function handle(): int
    {
        $rows = SetReview::whereNull('product_id')->where('status', SetReview::PUBLISHED)->get()
            ->map(fn (SetReview $s) => [$s, Product::where('slug', $s->product_slug)->first()])
            ->filter(fn (array $pair) => $pair[1] !== null);

        $this->table(['set review id', 'slug', 'product id', 'product slug'], $rows->map(fn ($p) => [$p[0]->id, $p[0]->slug, $p[1]->id, $p[1]->slug])->all());

        if (! $this->option('dry-run')) {
            // Model update on purpose: the saving hook derives is_published from status.
            $rows->each(fn (array $p) => $p[0]->update(['product_id' => $p[1]->id, 'product_slug' => $p[1]->slug, 'status' => SetReview::DRAFT]));
        }
        $this->info(($this->option('dry-run') ? 'Dry run, would change ' : 'Changed ').$rows->count().' set review(s).');

        return self::SUCCESS;
    }
}
