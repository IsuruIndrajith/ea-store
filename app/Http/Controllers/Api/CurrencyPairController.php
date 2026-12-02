<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CurrencyPair;
use Illuminate\Http\JsonResponse;

class CurrencyPairController extends Controller
{
    public function index(): JsonResponse
    {
        $data = CurrencyPair::query()
            ->where('is_active', true)
            ->withCount(['products as product_count' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn (CurrencyPair $p) => [
                'slug' => $p->slug,
                'symbol' => $p->symbol,
                'heading' => $p->heading,
                'intro' => $p->intro,
                'meta_title' => $p->meta_title,
                'meta_description' => $p->meta_description,
                'sort_order' => $p->sort_order,
                'product_count' => $p->product_count,
            ]);

        return response()->json(['data' => $data]);
    }
}
