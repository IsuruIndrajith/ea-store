<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\EaCategory;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    private const NEW_PARAMS = ['ea_category', 'currency_pair', 'platform', 'q', 'sort', 'page', 'per_page'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Product::query()
            ->where('is_active', true)
            ->with(['categories', 'setReview', 'eaCategories', 'currencyPairs'])
            ->withExists(['signals as has_primary_signal' => fn ($q) => $q->where('is_primary', true)]);

        if ($this->param($request, 'ea_category') !== '') {
            $query->whereHas('eaCategories', fn ($q) => $q->where('slug', $this->param($request, 'ea_category'))->where('is_active', true));
        }
        if ($this->param($request, 'currency_pair') !== '') {
            $query->whereHas('currencyPairs', fn ($q) => $q->where('slug', $this->param($request, 'currency_pair'))->where('is_active', true));
        }
        if ($this->param($request, 'platform') !== '') {
            $query->where('platform', 'like', '%'.$this->like($this->param($request, 'platform')).'%');
        }
        if ($this->param($request, 'q') !== '') {
            $query->where('name', 'like', '%'.$this->like($this->param($request, 'q')).'%');
        }

        // No new param at all keeps the legacy id order; otherwise the default sort is "popular".
        $sort = $this->param($request, 'sort');
        if (! $request->hasAny(self::NEW_PARAMS)) {
            $query->orderBy('id');
        } elseif (in_array($sort, ['price-asc', 'price-desc'], true)) {
            $query->orderBy('sale_price_cents', $sort === 'price-asc' ? 'asc' : 'desc')->orderBy('id');
        } elseif ($sort === 'newest') {
            $query->orderByRaw('COALESCE(published_at, created_at) desc')->orderByDesc('id');
        } else {
            if ($cat = $this->param($request, 'ea_category')) {
                // Order set by hand in the admin; equal positions fall through to "popular".
                $query->orderBy(DB::table('ea_category_product')->select('position')->whereColumn('product_id', 'products.id')
                    ->where('ea_category_id', EaCategory::where('slug', $cat)->value('id')));
            }
            $query->orderByDesc('reviews')->orderBy('id');
        }

        if ($request->hasAny(['page', 'per_page'])) {
            $perPage = (int) ($this->param($request, 'per_page') ?: 24);
            $perPage = $perPage < 1 ? 24 : min($perPage, 48);

            return ProductResource::collection($query->paginate($perPage));
        }

        return ProductResource::collection($query->get());
    }

    /** Scalar query value; array/non-string params (?q[]=x) are ignored, never a 500. */
    private function param(Request $request, string $key): string
    {
        $v = $request->query($key);

        return is_string($v) ? $v : '';
    }

    private function like(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    public function show(Request $request, string $slug): ProductResource
    {
        $secret = config('services.ea_store.preview_secret', '');
        $preview = $secret !== '' && hash_equals($secret, (string) $request->query('preview_token', ''));

        $product = Product::query()
            ->when(! $preview, fn ($q) => $q->where('is_active', true))
            ->where('slug', $slug)
            ->with(['categories', 'setReview', 'eaCategories', 'currencyPairs'])
            ->withExists(['signals as has_primary_signal' => fn ($q) => $q->where('is_primary', true)])
            ->firstOrFail();

        return new ProductResource($product);
    }
}
