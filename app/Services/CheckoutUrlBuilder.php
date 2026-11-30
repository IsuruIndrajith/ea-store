<?php

namespace App\Services;

class CheckoutUrlBuilder
{
    public function build(?string $productId, ?string $variationId, string $slug, string $medium = 'product_page'): ?string
    {
        if (empty($productId) || ! config('checkout.enabled')) {
            return null;
        }

        if (! ctype_digit($productId)) {
            return null;
        }

        $base = rtrim(config('checkout.base_url'), '/').'/';

        // Hard-allowlist: only build URLs for the configured host.
        if (parse_url($base, PHP_URL_HOST) !== config('checkout.allowed_host')) {
            return null;
        }

        $params = [
            'add-to-cart' => $productId,
            'utm_source' => config('checkout.utm_source'),
            'utm_medium' => $medium,
            'utm_campaign' => $slug,
        ];

        if (! empty($variationId) && ctype_digit($variationId)) {
            $params['variation_id'] = $variationId;
        }

        return $base.'?'.http_build_query($params);
    }
}
