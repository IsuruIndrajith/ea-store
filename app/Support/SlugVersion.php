<?php

namespace App\Support;

class SlugVersion
{
    /** Removes version tokens (patterns in config/slugs.php) from a slug. Returns '' when nothing is left. */
    public static function strip(string $slug): string
    {
        foreach ((array) config('slugs.version_patterns', []) as $pattern) {
            $slug = preg_replace($pattern, '-', $slug) ?? $slug;
        }

        return trim(preg_replace('/-{2,}/', '-', $slug), '-');
    }

    public static function hasVersion(string $slug): bool
    {
        return self::strip($slug) !== trim($slug, '-');
    }
}
