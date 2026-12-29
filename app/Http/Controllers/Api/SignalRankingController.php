<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\ProductSignal;
use App\Support\Mql5Scrub;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Public live-signal rankings: published products, primary signal only. The only MQL5 link is the detail page's signal_url. */
class SignalRankingController extends Controller
{
    /** sort name => [column or 'score', direction]. Unknown sort gives 422. */
    private const SORTS = [
        'score' => ['score', 'desc'], 'monthly_gain' => ['monthly_gain_pct', 'desc'], 'growth' => ['growth_pct', 'desc'],
        'drawdown' => ['max_drawdown_pct', 'asc'], 'profit_factor' => ['profit_factor', 'desc'],
        'recovery_factor' => ['recovery_factor', 'desc'], 'win_rate' => ['win_rate_pct', 'desc'], 'weeks' => ['weeks', 'desc'],
    ];

    public function index(Request $request): JsonResponse
    {
        $sort = $request->query('sort', 'score');
        if (! is_string($sort) || ! isset(self::SORTS[$sort])) {
            return response()->json(['message' => 'Invalid sort.', 'errors' => ['sort' => ['Allowed: '.implode(', ', array_keys(self::SORTS))]]], 422);
        }
        $rows = $this->order($this->eligible()->get(), $sort)->values()
            ->map(fn (ProductSignal $s, $i) => $this->row($s, $i + 1))->all();

        return response()->json(Mql5Scrub::clean(['data' => $rows, 'meta' => ['sort' => $sort, 'sorts' => array_keys(self::SORTS)]]));
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $rank = $this->order($this->eligible()->get(), 'score')->values()->search(fn ($s) => $s->product->slug === $slug);
        abort_if($rank === false, 404);
        $s = $this->eligible()->get()->first(fn ($s) => $s->product->slug === $slug);
        $p = (new ProductResource($s->product))->toArray($request);

        $row = $this->row($s, $rank + 1) + [
            'sharpe' => $s->sharpe, 'trades_per_week' => $s->trades_per_week, 'avg_holding_hours' => $s->avg_holding_hours,
            'long_pct' => $s->long_pct, 'symbols' => $s->symbols, 'monthly_returns' => $s->monthly_returns,
            'equity' => $s->equity, 'currency' => $s->currency,
            'growth_history' => $s->growth_history, 'profit' => $s->profit, 'balance' => $s->balance,
            'initial_deposit' => $s->initial_deposit, 'deposits' => $s->deposits, 'withdrawals' => $s->withdrawals,
            'algo_trading_pct' => $s->algo_trading_pct, 'max_deposit_load_pct' => $s->max_deposit_load_pct, 'trading_activity_pct' => $s->trading_activity_pct,
            'score_breakdown' => array_map(fn ($v) => (int) round($v * 100), $s->scoreParts()),
        ];
        $row['product'] += array_intersect_key($p, array_flip(['robots', 'buy_url', 'price', 'sale_price', 'is_purchasable', 'platform', 'market']));

        return response()->json(['data' => Mql5Scrub::clean($row) + ['signal_url' => 'https://www.mql5.com/en/signals/'.$s->mql5_signal_id]]);
    }

    private function eligible()
    {
        return ProductSignal::where('is_primary', true)->with('product')
            ->whereHas('product', fn ($q) => $q->where('is_active', true));
    }

    /** Nulls last, ties by product id. */
    private function order(Collection $rows, string $sort): Collection
    {
        [$col, $dir] = self::SORTS[$sort];
        $val = fn (ProductSignal $s) => match ($col) {
            'score' => $s->score(),
            'monthly_gain_pct' => $s->monthlyGain(),
            'weeks' => $s->daysInHistory(),
            default => $s->{$col},
        };

        return $rows->sort(function (ProductSignal $a, ProductSignal $b) use ($val, $dir) {
            [$x, $y] = [$val($a), $val($b)];
            if ($x === null || $y === null) {
                return ($x === null) <=> ($y === null) ?: $a->product_id <=> $b->product_id;
            }

            return ($dir === 'asc' ? $x <=> $y : $y <=> $x) ?: $a->product_id <=> $b->product_id;
        });
    }

    private function row(ProductSignal $s, int $rank): array
    {
        $p = $s->product;

        return [
            'rank' => $rank,
            'product' => ['slug' => $p->slug, 'name' => $p->name, 'version' => $p->version, 'thumbnail_url' => ProductResource::absUrl($p->thumbnail_url), 'url' => '/product/'.$p->slug],
            'score' => $s->score(), 'growth_pct' => $s->growth_pct, 'monthly_gain_pct' => $s->monthlyGain(),
            'max_drawdown_pct' => $s->max_drawdown_pct, 'profit_factor' => $s->profit_factor, 'recovery_factor' => $s->recovery_factor,
            'win_rate_pct' => $s->win_rate_pct, 'weeks' => $s->weeks, 'days' => $s->daysInHistory(), 'trades' => $s->trades, 'curve' => $s->curve,
            'updated_at' => $s->widget_fetched_at?->toIso8601String(), 'stats_updated_at' => $s->stats_updated_at?->toIso8601String(),
        ];
    }
}
