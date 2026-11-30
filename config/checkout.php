<?php

return [
    'enabled' => env('CHECKOUT_ENABLED', true),
    'base_url' => env('BESTFOREXTOOL_CHECKOUT_BASE', 'https://bestforextool.com/checkout/'),
    'allowed_host' => 'bestforextool.com',
    'utm_source' => 'top10ea',
    'utm_campaign_default' => 'buy_now',
];
