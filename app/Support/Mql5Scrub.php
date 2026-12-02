<?php

namespace App\Support;

/** Output-only scrub of mql5.com links (never writes to the DB). Reusable by any API resource. */
class Mql5Scrub
{
    // mql5.com or *.mql5.com only; rejects notmql5.com and mql5.com.evil.example.
    private const URL = '(?<![\w.@-])(?:https?://)?(?:[a-z0-9-]+\.)*mql5\.com(?![a-z0-9-]|\.[a-z0-9])[^\s)\]"\'<>]*';

    /** Recursively clean strings inside scalars/arrays; other types pass through. */
    public static function clean(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = array_map(fn ($v) => self::clean($v), $value);

            // Lists drop scrubbed-away items (no nulls in JSON arrays); assoc arrays keep keys.
            return array_is_list($value)
                ? array_values(array_filter($out, fn ($v) => $v !== null && $v !== ''))
                : $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match('~^\s*'.self::URL.'\s*$~i', $value)) {
            return null;
        }
        $value = preg_replace('~\[([^\]]*)\]\(\s*'.self::URL.'\s*\)~i', '$1', $value) ?? $value;

        return preg_replace('~'.self::URL.'~i', '', $value) ?? $value;
    }
}
