<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Bundle;
use App\Services\CheckoutUrlBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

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
            ->with(['products' => fn ($q) => $q->where('is_active', true)->with('setReview')])->first();
        if (! $b) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $b->item_count = $b->products->count();

        return response()->json(['data' => $this->card($b) + [
            'long_description' => $b->long_description,
            'meta_title' => $b->meta_title,
            'meta_description' => $b->meta_description,
            'robots' => $b->robots,
            'og_image' => ProductResource::ogImageUrl($b->og_image),
            'updated_at' => $b->updated_at?->toIso8601String(),
            'plans' => collect($b->plans ?? [])->map(fn ($pl) => [
                'label' => $pl['label'],
                'price' => ($pl['price_cents'] ?? null) === null ? null : $pl['price_cents'] / 100,
                'buy_url' => $this->url($b, $pl['variation_id']),
            ])->values()->all(),
            'items' => $b->products->map(fn ($p) => [
                'position' => $p->pivot->position,
                'product' => ['slug' => $p->slug, 'name' => $p->name, 'platform' => $p->platform,
                    'thumbnail_url' => ProductResource::absUrl($p->thumbnail_url), 'rating' => (float) $p->rating,
                    'short_description' => $p->short_description ?? $p->extended['short_description'] ?? null,
                    'verdict' => $this->verdict($p),
                    'price' => $p->sale_price_cents > 0 ? $p->sale_price_cents / 100 : ($p->price_cents > 0 ? $p->price_cents / 100 : null)],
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
            'buy_url' => $this->url($b, $b->defaultVariationId()),
            'item_count' => (int) $b->item_count,
        ];
    }

    private function url(Bundle $b, ?string $variationId): ?string
    {
        return app(CheckoutUrlBuilder::class)->build($b->checkout_product_id, $variationId, $b->slug, $b->type.'_page');
    }

    private function verdict($p): ?string
    {
        $sr = $p->setReview;
        $md = $sr && $sr->is_published ? ($sr->content['final_verdict'] ?? null) : null;
        if (! is_string($md) || trim($md) === '') {
            return null;
        }
        $text = html_entity_decode(strip_tags(Str::markdown($md, ['html_input' => 'strip'])), ENT_QUOTES);
        $text = trim(preg_replace('/\s+/', ' ', str_replace(['#', '*', '<', '>'], '', $text)));

        return $text === '' ? null : Str::limit($text, 160, '…', true);
    }
}
