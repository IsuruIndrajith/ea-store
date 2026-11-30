<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CheckoutClick;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CheckoutClickController extends Controller
{
    public function store(Request $request, string $slug): Response
    {
        $product = Product::where('slug', $slug)->firstOrFail();

        $data = $request->validate([
            'medium' => ['nullable', 'string', 'in:product_page,listing_card'],
        ]);

        $referrerPath = null;
        $referrer = $request->header('Referer', '');
        if ($referrer) {
            $parsed = parse_url($referrer, PHP_URL_PATH);
            $referrerPath = is_string($parsed) ? substr($parsed, 0, 500) : null;
        }

        CheckoutClick::create([
            'product_id' => $product->id,
            'medium' => $data['medium'] ?? 'product_page',
            'referrer_path' => $referrerPath,
        ]);

        return response()->noContent();
    }
}
