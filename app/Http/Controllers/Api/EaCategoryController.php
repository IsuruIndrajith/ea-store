<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EaCategory;
use Illuminate\Http\JsonResponse;

class EaCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = EaCategory::query()
            ->where('is_active', true)
            ->with(['parent', 'products' => fn ($q) => $q->where('is_active', true)->select('products.id')])
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $data = $rows->map(function (EaCategory $c) use ($rows) {
            // Group = distinct active products across its active children.
            $products = $rows->where('parent_id', $c->id)->flatMap->products->merge($c->products)->unique('id');

            return [
                'slug' => $c->slug,
                'path' => $c->path,
                'name' => $c->name,
                'parent_slug' => $c->parent?->slug,
                'heading' => $c->heading,
                'intro' => $c->intro,
                'meta_title' => $c->meta_title,
                'meta_description' => $c->meta_description,
                'sort_order' => $c->sort_order,
                'product_count' => $products->count(),
            ];
        })->values();

        return response()->json(['data' => $data]);
    }
}
