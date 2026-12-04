<?php

// NOTE: this file is duplicated in ea-hub and ea-store (same patterns). Keep both in sync.
return [
    /*
     * Regexes applied to an already-slugified string (lowercase, hyphen separated, dots removed,
     * so "V6.16" is "v616", "v6_16" is "v6-16", "version 6" is "version-6"). Matches are removed.
     * A version is only removed at the END of the slug (optionally followed by mt4/mt5), so names like
     * "v2-trend", "pro-v8-engine", mt5, ai-3-pairs or gold-scalper-2000 survive.
     */
    'version_patterns' => [
        '/(?<![a-z0-9])(?:v|ver|version)-?\d+(?:-\d+)*(?=(?:-mt[45])*$)/',
    ],
];
