<?php

// NOTE: this file is duplicated in ea-hub and ea-store (same patterns). Keep both in sync.
return [
    /*
     * Regexes applied to an already-slugified string (lowercase, hyphen separated, dots removed,
     * so "V6.16" is "v616" and "version 6" is "version-6"). Matches are removed from the slug.
     * Boundaries are "not a letter/digit" so names like mt5, ai-3-pairs or gold-scalper-2000 survive.
     */
    'version_patterns' => [
        '/(?<![a-z0-9])v\d+(?![a-z0-9])/',                 // v616, v6, v123 (v1.2.3)
        '/(?<![a-z0-9])(?:version|ver)-\d+(?![a-z0-9])/',  // version-6, ver-2
    ],
];
