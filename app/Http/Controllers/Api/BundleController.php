<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Services\CheckoutUrlBuilder;
use Illuminate\Http\JsonResponse;

class BundleController extends Controller
{
    public function memberships(): JsonResponse
    {
        return $this->index('membership');
    }

    public function bundles(): JsonResponse
    {
        return $this->index('bundle');
    }

    public function membership(string $slug): JsonResponse
    {
        return $this->show('membership', $slug);
    }

    public function bundle(string $slug): JsonResponse
    {
        return $this->show('bundle', $slug);
    }

    private function index(string $type): JsonResponse
    {
        $rows = Bundle::where('type', $type)->where('is_published', true)->orderBy('name')
            ->withCount(['products as item_count' => fn ($q) => $q->where('is_active', true)])->get();

        return response()->json(['data' => $rows->map(fn ($b) => $this->card($b))->all()]);
    }

    private function show(string $type, string $slug): JsonResponse
    {
        $b = Bundle::where('type', $type)->where('is_published', true)->where('slug', $slug)
            ->with(['products' => fn ($q) => $q->where('is_active', true)])->first();
        if (! $b) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $b->item_count = $b->products->count();

        return response()->json(['data' => $this->card($b) + [
            'long_description' => $b->long_description,
            'meta_title' => $b->meta_title,
            'meta_description' => $b->meta_description,
            'items' => $b->products->map(fn ($p) => [
                'position' => $p->pivot->position,
                'product' => ['slug' => $p->slug, 'name' => $p->name, 'platform' => $p->platform,
                    'thumbnail_url' => $p->thumbnail_url, 'rating' => (float) $p->rating],
            ])->values()->all(),
        ]]);
    }

    private function card(Bundle $b): array
    {
        return [
            'slug' => $b->slug,
            'type' => $b->type,
            'name' => $b->name,
            'short_description' => $b->short_description,
            'image_url' => $b->image_url, // stored as-is (absolute); no host rewriting
            'price' => $b->price_cents === null ? null : $b->price_cents / 100,
            'buy_url' => app(CheckoutUrlBuilder::class)->build($b->checkout_product_id, $b->checkout_variation_id, $b->slug, $b->type.'_page'),
            'item_count' => (int) $b->item_count,
        ];
    }
}
