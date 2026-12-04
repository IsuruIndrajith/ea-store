<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Services\HubImageLocalizer;
use App\Services\TaxonomySync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSyncController extends Controller
{
    public function __invoke(Request $request): ProductResource
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:255', 'alpha_dash:ascii'],
            'name' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:50'],
            'platform' => ['required', 'string', 'max:50'],
            'market' => ['required', 'string', 'max:100'],
            'categories' => ['array'],
            'categories.*' => ['string'],
            'price_cents' => ['required', 'integer', 'min:0'],
            'sale_price_cents' => ['required', 'integer', 'min:0'],
            'hue' => ['integer', 'min:0', 'max:360'],
            'growth' => ['numeric'],
            'drawdown' => ['numeric'],
            'description' => ['nullable', 'string'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'short_description' => ['nullable', 'string'],
            'features' => ['array'],
            'features.*' => ['string'],
            'vendor_url' => ['nullable', 'string', 'max:500'],
            'myfxbook_link' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
            'thumbnail_url' => ['nullable', 'string', 'max:500'],
            'extended' => ['nullable', 'array'],
            'set_review_data' => ['nullable', 'array'],
            'checkout_product_id' => ['nullable', 'string', 'max:20'],
            'checkout_variation_id' => ['nullable', 'string', 'max:20'],
        ] + TaxonomySync::RULES);

        TaxonomySync::validate($data);

        $data = $this->localizeImages($data);

        return DB::transaction(fn () => $this->store($data));
    }

    /** Downloads run before the DB transaction so slow hub requests never hold a lock. */
    private function localizeImages(array $data): array
    {
        $locked = Product::where('slug', $data['slug'])->value('locked_fields') ?? [];
        $img = app(HubImageLocalizer::class);
        $slug = $data['slug'];
        // Locked fields are skipped: the stored value wins in store() anyway.
        if (isset($data['thumbnail_url']) && ! in_array('thumbnail_url', $locked, true)) {
            $data['thumbnail_url'] = $img->localize($data['thumbnail_url'], $slug, 'thumb');
        }
        if (is_array($data['extended'] ?? null)) {
            if (is_array($data['extended']['images'] ?? null) && ! in_array('extended.images', $locked, true)) {
                $data['extended']['images'] = $img->images($data['extended']['images'], $slug);
            }
            foreach ($data['extended'] as $k => $v) {
                if ($k !== 'images' && ! in_array($k === 'short_description' ? $k : "extended.$k", $locked, true)) {
                    $data['extended'][$k] = $img->markdownTree($v, $slug);
                }
            }
        }
        if (is_array($data['set_review_data'] ?? null)) {
            $data['set_review_data'] = $img->markdownTree($data['set_review_data'], $slug);
        }

        return $data;
    }

    private function store(array $data): ProductResource
    {
        $existing = Product::where('slug', $data['slug'])->first();
        $locked = $existing?->locked_fields ?? [];
        $skipped = [];

        $updateData = [
            'name' => $data['name'],
            'version' => $data['version'],
            'platform' => $data['platform'],
            'market' => $data['market'],
            'price_cents' => $data['price_cents'],
            'sale_price_cents' => $data['sale_price_cents'],
            'hue' => $data['hue'] ?? 0,
            'growth' => $data['growth'] ?? 0,
            'drawdown' => $data['drawdown'] ?? 0,
            'description' => $data['description'] ?? null,
            'features' => $data['features'] ?? [],
            'vendor_url' => $data['vendor_url'] ?? null,
            'myfxbook_link' => $data['myfxbook_link'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'set_review_data' => $data['set_review_data'] ?? null,
        ];

        // Use array_key_exists so omitting the key leaves the stored value alone;
        // only an explicit null clears it.
        if (array_key_exists('checkout_product_id', $data)) {
            $updateData['checkout_product_id'] = $data['checkout_product_id'];
        }
        if (array_key_exists('checkout_variation_id', $data)) {
            $updateData['checkout_variation_id'] = $data['checkout_variation_id'];
        }

        // Editor-owned fields: written only when present in the payload and not locked.
        foreach (['short_description', 'thumbnail_url', 'meta_title', 'meta_description'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            if (in_array($key, $locked, true)) {
                $skipped[] = $key;
            } else {
                $updateData[$key] = $data[$key];
            }
        }

        // extended: payload replaces it, except locked sub-keys keep their stored value.
        $extended = $data['extended'] ?? null;
        $stored = $existing?->extended ?? [];
        foreach (['description_md', 'images', 'short_description'] as $sub) {
            $lockKey = $sub === 'short_description' ? 'short_description' : "extended.$sub";
            if (! in_array($lockKey, $locked, true)) {
                continue;
            }
            if (is_array($extended) && array_key_exists($sub, $extended)) {
                $skipped[] = $lockKey;
            }
            unset($extended[$sub]);
            if (array_key_exists($sub, $stored)) {
                $extended[$sub] = $stored[$sub];
            }
        }
        $updateData['extended'] = $extended ?: null;

        $product = Product::updateOrCreate(
            ['slug' => $data['slug']],
            $updateData
        );

        if (! empty($data['categories'])) {
            $categoryIds = collect($data['categories'])->map(function (string $slug) {
                return Category::firstOrCreate(
                    ['slug' => $slug],
                    ['name' => ucwords(str_replace(['-', '_'], ' ', $slug))]
                )->id;
            });

            $product->categories()->sync($categoryIds);
        }

        $result = TaxonomySync::apply($product, $data, $locked);

        return (new ProductResource($product->load('categories', 'eaCategories', 'currencyPairs')))->additional([
            'skipped_locked' => array_values(array_unique(array_merge($skipped, $result['skipped_locked']))),
            'created_inactive' => $result['created_inactive'],
        ]);
    }
}
