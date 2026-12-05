<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SetReviewResource;
use App\Models\Product;
use App\Models\Redirect;
use App\Models\SetReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SetReviewSyncController extends Controller
{
    public function __invoke(Request $request): SetReviewResource
    {
        set_time_limit(120);

        $data = $request->validate([
            'product_slug' => ['required', 'string', 'max:255'],
            'external_id' => ['nullable', 'string', 'max:191'],
            'slug' => ['nullable', 'string', 'max:255'],
            'h1' => ['nullable', 'string', 'max:255'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'focus_keyword' => ['nullable', 'string', 'max:255'],
            'thumbnail_url' => ['nullable', 'string', 'max:500'],
            'content' => ['nullable', 'array'],
        ]);

        // The import token can never change visibility: dropped and logged, like the product sync.
        $ignored = array_values(array_intersect(['is_published', 'status', 'published_at'], array_keys($request->all())));
        if ($ignored) {
            Log::warning('set review sync: ignored publish fields', ['product_slug' => $data['product_slug'], 'keys' => $ignored]);
        }

        // external_id survives a store slug rename; the slug is only the fallback for legacy data.
        $product = (isset($data['external_id']) ? Product::where('external_id', $data['external_id'])->first() : null)
            ?? Product::where('slug', $data['product_slug'])->first()
            ?? (($moved = Redirect::claimableBehind($data['product_slug'], $data['external_id'] ?? null)) ? $moved : null); // old slug of a renamed product

        $slug = $data['slug'] ?? Str::slug($data['product_slug'].'-settings-guide');

        $setReview = ($product ? SetReview::where('product_id', $product->id)->first() : null)
            ?? SetReview::firstOrNew(['product_slug' => $product?->slug ?? $data['product_slug']]);
        // Published in the store: a re-import changes nothing (slug and URL included), same as live products.
        if ($setReview->exists && $setReview->is_published) {
            Log::info('set review sync: re-import skipped, set review is published', ['set_review_id' => $setReview->id]);

            return (new SetReviewResource($setReview))->additional(['frozen' => true]);
        }
        $setReview->exists || $setReview->is_published = false; // new records land unpublished; existing keep the store value
        $setReview->fill(
            [
                'product_id' => $product?->id,
                'product_slug' => $product?->slug ?? $data['product_slug'],
                'slug' => $slug,
                'h1' => $data['h1'] ?? null,
                'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null,
                'focus_keyword' => $data['focus_keyword'] ?? null,
                'thumbnail_url' => $data['thumbnail_url'] ?? null,
                'content' => $data['content'] ?? null,
            ]
        )->save();

        return new SetReviewResource($setReview);
    }
}
