<?php

namespace App\Support;

use App\Models\CurrencyPair;
use App\Models\EaCategory;

class TaxonomySeed
{
    private const CATEGORIES = [
        ['forex-ea', 'forex-ea', 'Forex EA', null, 10],
        ['forex-ea-mt4', 'forex-ea/mt4', 'Meta Trader 4', 'forex-ea', 11],
        ['forex-ea-mt5', 'forex-ea/mt5', 'Meta Trader 5', 'forex-ea', 12],
        ['forex-indicator', 'forex-indicator', 'Forex Indicator', null, 20],
        ['forex-indicator-mt4', 'forex-indicator/mt4', 'MT4 Indicator', 'forex-indicator', 21],
        ['forex-indicator-mt5', 'forex-indicator/mt5', 'MT5 Indicator', 'forex-indicator', 22],
        ['low-drawdown-ea', 'low-drawdown-ea', 'Low Drawdown EA', null, 30],
        ['low-drawdown-ea-mt4', 'low-drawdown-ea/mt4', 'Meta Trader 4', 'low-drawdown-ea', 31],
        ['low-drawdown-ea-mt5', 'low-drawdown-ea/mt5', 'Meta Trader 5', 'low-drawdown-ea', 32],
        ['myfxbook-ea', 'myfxbook-ea', 'Myfxbook EA', null, 40],
        ['live-signal-ea', 'live-signal-ea', 'Live Signal EA', null, 50],
        ['source-code', 'source-code', 'Source Code', null, 60],
    ];

    private const PAIRS = ['XAUUSD' => 10, 'BTCUSD' => 20, 'EURUSD' => 30, 'GBPUSD' => 40, 'AUDCAD' => 50, 'XAGUSD' => 60];

    /** Insert-if-missing by slug; never renames or reactivates existing rows. */
    public static function run(): void
    {
        foreach (self::CATEGORIES as [$slug, $path, $name, $parent, $sort]) {
            if (EaCategory::where('slug', $slug)->exists()) {
                continue;
            }
            EaCategory::create([
                'slug' => $slug, 'path' => $path, 'name' => $name, 'sort_order' => $sort, 'is_active' => true,
                'parent_id' => $parent ? EaCategory::where('slug', $parent)->value('id') : null,
            ]);
        }

        foreach (self::PAIRS as $symbol => $sort) {
            if (! CurrencyPair::where('slug', strtolower($symbol))->exists()) {
                CurrencyPair::create(['symbol' => $symbol, 'slug' => strtolower($symbol), 'sort_order' => $sort, 'is_active' => true]);
            }
        }
    }
}
