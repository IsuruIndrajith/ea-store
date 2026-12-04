<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\TaxonomySync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductTaxonomyController extends Controller
{
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        // Same identity rules as the product sync: external_id first, slug only for a product that has none.
        $ext = $request->input('external_id');
        $product = (is_string($ext) && $ext !== '' ? Product::where('external_id', $ext)->first() : null)
            ?? Product::where('slug', $slug)->whereNull('external_id')->first();
        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }
        $data = $request->validate(TaxonomySync::RULES);
        TaxonomySync::validate($data);

        if ($product->status !== Product::DRAFT) {
            return response()->json(['data' => ['slug' => $product->slug], 'skipped_locked' => [], 'created_inactive' => [], 'frozen' => true]);
        }

        $result = DB::transaction(fn () => TaxonomySync::apply($product, $data, $product->locked_fields ?? []));
        $product->load('eaCategories', 'currencyPairs');

        return response()->json([
            'data' => [
                'slug' => $product->slug,
                'ea_categories' => $product->eaCategories->where('is_active', true)->sortBy('sort_order')->pluck('slug')->values(),
                'currency_pairs' => $product->currencyPairs->where('is_active', true)->sortBy('sort_order')->pluck('slug')->values(),
            ],
        ] + $result);
    }
}
