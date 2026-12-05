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
        $rows = collect();
        foreach (SetReview::whereNull('product_id')->where('status', SetReview::PUBLISHED)->get() as $s) {
            $p = Product::where('slug', $s->product_slug)->first();
            if (! $p) {
                continue;
            }
            $skip = SetReview::where('product_id', $p->id)->exists() ? 'product already has a set review'
                : ($s->external_id !== null && $s->external_id !== $p->external_id ? 'belongs to another ea-hub EA' : null);
            if ($skip) {
                $this->warn("Skipped set review {$s->id}: {$skip}.");

                continue;
            }
            $rows->push([$s, $p]);
        }

        $this->table(['set review id', 'slug', 'product id', 'product slug'], $rows->map(fn ($r) => [$r[0]->id, $r[0]->slug, $r[1]->id, $r[1]->slug])->all());

        if (! $this->option('dry-run')) {
            // Model save on purpose: the saving hook derives is_published from status. linkTo also clears published_at.
            $rows->each(fn (array $r) => $r[0]->linkTo($r[1]));
        }
        $this->info(($this->option('dry-run') ? 'Dry run, would change ' : 'Changed ').$rows->count().' set review(s).');

        return self::SUCCESS;
    }
}
