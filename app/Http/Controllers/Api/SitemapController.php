<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use App\Models\ProductSignal;
use App\Models\SetReview;
use Illuminate\Http\JsonResponse;

/** Every published AND indexable public URL. Not paginated (shortcut: fine below ~40k URLs, split by type after that). */
class SitemapController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $enc = fn (string $path) => implode('/', array_map('rawurlencode', explode('/', trim($path, '/'))));
        $rows = [];
        $add = function (string $type, string $path, $updated) use (&$rows) {
            $rows[] = ['type' => $type, 'path' => $path, 'updated_at' => $updated?->toIso8601String()];
        };

        foreach (Product::where('is_active', true)->where('robots', 'index')->get(['slug', 'updated_at']) as $p) {
            $add('product', '/product/'.$enc($p->slug), $p->updated_at);
        }
        foreach (SetReview::where('is_published', true)->where('robots', 'index')->get(['slug', 'updated_at']) as $s) {
            $add('set_review', '/setting-reviews/'.$enc($s->slug), $s->updated_at);
        }
        foreach (Bundle::where('is_published', true)->where('robots', 'index')->whereIn('type', ['bundle', 'membership'])->get(['slug', 'type', 'updated_at']) as $b) {
            $add($b->type, ($b->type === 'bundle' ? '/ea-bundles/' : '/memberships/').$enc($b->slug), $b->updated_at);
        }

        // Learn-more pages: same rule as the rankings API (primary signal, active product) plus the product's robots.
        foreach (ProductSignal::where('is_primary', true)->whereHas('product', fn ($q) => $q->where('is_active', true)->where('robots', 'index'))->with('product:id,slug')->get() as $s) {
            $add('signal_ranking', '/live-signal-ea/'.$enc($s->product->slug), $s->updated_at);
        }

        // Listings are indexed even when empty (OQ4); the date follows the newest active product.
        $newest = fn ($row) => collect([$row->updated_at, $row->products->max('updated_at')])->filter()->max();
        $cats = EaCategory::where('is_active', true)->with(['products' => fn ($q) => $q->where('is_active', true)])->get();
        $parents = $cats->pluck('parent_id')->filter()->unique();
        foreach ($cats->reject(fn ($c) => $parents->contains($c->id)) as $c) {
            $add('ea_category', '/'.$enc($c->path), $newest($c));
        }
        foreach (CurrencyPair::where('is_active', true)->with(['products' => fn ($q) => $q->where('is_active', true)])->get() as $c) {
            $add('currency_pair', '/pairs/'.$enc($c->slug), $newest($c));
        }

        usort($rows, fn ($a, $b) => [$a['type'], $a['path']] <=> [$b['type'], $b['path']]);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows)]]);
    }
}
