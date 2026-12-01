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
        $product = Product::where('slug', $slug)->first();
        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        $data = $request->validate(TaxonomySync::RULES);
        TaxonomySync::validate($data);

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
