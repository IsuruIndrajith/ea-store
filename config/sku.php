<?php

return [
    // Public EA ID format: prefix + zero-padded number (T10EA-0001). Fix this before running products:assign-skus.
    'prefix' => 'T10EA-',
    'pad' => 4,
    // Longest allowed number (digits). Caps input and the suggested next ID.
    'max_digits' => 6,
    // Publishing is blocked while the EA has no SKU.
    'required_for_publish' => env('SKU_REQUIRED_FOR_PUBLISH', true),
];
