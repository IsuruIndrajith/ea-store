<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class ReservedSegments
{
    public const LIST = [
        'shop', 'tools', 'cart', 'account', 'product', 'category', 'blog', 'setting-reviews', 'pairs',
        'memberships', 'ea-bundles', 'contact-us', 'about-us', 'sitemap.xml', 'robots.txt', 'api', 'admin',
    ];

    public static function isReserved(string $value): bool
    {
        return in_array(strtolower($value), self::LIST, true);
    }

    /** Throws a ValidationException when $slug, or the first segment of $path, is reserved. */
    public static function assertAllowed(?string $slug, ?string $path = null): void
    {
        $first = $path === null ? null : explode('/', trim($path, '/'))[0];

        foreach (['slug' => $slug, 'path' => $first] as $field => $value) {
            if ($value !== null && self::isReserved($value)) {
                throw ValidationException::withMessages([
                    $field => "\"{$value}\" is a reserved URL segment and cannot be used.",
                ]);
            }
        }
    }
}
