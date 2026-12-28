<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductSignal extends Model
{
    /** Fields editors type in; changing one stamps stats_updated_at. */
    public const EDITOR_FIELDS = ['monthly_gain_pct', 'max_drawdown_pct', 'profit_factor', 'recovery_factor', 'win_rate_pct', 'sharpe', 'weeks', 'trades_per_week', 'avg_holding_hours', 'long_pct', 'symbols', 'monthly_returns', 'growth_history', 'profit', 'balance', 'initial_deposit', 'deposits', 'withdrawals', 'algo_trading_pct', 'max_deposit_load_pct', 'trading_activity_pct'];

    protected $guarded = [];

    protected function casts(): array
    {
        $floats = array_fill_keys(['growth_pct', 'equity', 'monthly_gain_pct', 'max_drawdown_pct', 'profit_factor', 'recovery_factor', 'win_rate_pct', 'sharpe', 'trades_per_week', 'avg_holding_hours', 'long_pct', 'profit', 'balance', 'initial_deposit', 'deposits', 'withdrawals', 'algo_trading_pct', 'max_deposit_load_pct', 'trading_activity_pct'], 'float');

        return $floats + ['is_primary' => 'boolean', 'curve' => 'array', 'growth_history' => 'array', 'symbols' => 'array', 'monthly_returns' => 'array', 'widget_fetched_at' => 'datetime', 'stats_updated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $s) {
            if ($s->isDirty(self::EDITOR_FIELDS) && ! $s->isDirty('stats_updated_at')) {
                $s->stats_updated_at = now();
            }
        });
        static::saved(function (self $s) {
            if ($s->is_primary && ($s->wasRecentlyCreated || $s->wasChanged('is_primary'))) {
                static::where('product_id', $s->product_id)->whereKeyNot($s->id)->where('is_primary', true)->update(['is_primary' => false]);
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Age of the track record at the last widget refresh, so it always matches growth_pct.
     * shortcut: without an imported history it counts on from the last edit, so weeks must be updated with the other figures; store a start date if that is forgotten.
     */
    public function daysInHistory(): ?int
    {
        $history = $this->growth_history ?? [];
        $start = $history[0][1] ?? null;
        if ($start !== null) {
            $end = max(strtotime(end($history)[1]), $this->widget_fetched_at?->timestamp ?? 0);

            return max(0, intdiv($end - strtotime($start), 86400));
        }
        if ($this->weeks === null) {
            return null;
        }
        $since = $this->widget_fetched_at && $this->stats_updated_at ? $this->widget_fetched_at->timestamp - $this->stats_updated_at->timestamp : 0;

        return $this->weeks * 7 + intdiv(max(0, $since), 86400);
    }

    /**
     * Average month since the start, null under 30 days. The typed value only counts while growth or age is unknown:
     * editors tend to copy MQL5's "Monthly growth", which is the last month and not an average.
     */
    public function monthlyGain(): ?float
    {
        $days = $this->daysInHistory();
        if ($this->growth_pct === null || $days === null) {
            return $this->monthly_gain_pct;
        }
        if ($days < 30 || $this->growth_pct <= -100) {
            return null;
        }

        return round(((1 + $this->growth_pct / 100) ** (30.4375 / $days) - 1) * 100, 2);
    }

    private static function clamp(?float $v): float
    {
        return $v === null ? 0.0 : max(0.0, min(1.0, $v));
    }

    /** @return array<string, float> each part 0..1 */
    public function scoreParts(): array
    {
        $dd = $this->max_drawdown_pct;
        $gain = $this->monthlyGain();
        $days = $this->daysInHistory();
        $ratio = $gain === null || $dd === null ? null : ($dd > 0 ? $gain / $dd : ($gain > 0 ? 1.0 : 0.0));
        $months = collect($this->monthly_returns ?? [])->flatMap(fn ($m) => (array) $m)->filter(fn ($v) => is_numeric($v));

        return [
            'return_vs_drawdown' => self::clamp($ratio),
            'drawdown' => $dd === null ? 0.0 : self::clamp(1 - min($dd / 50, 1)),
            'profit_factor' => $this->profit_factor === null ? 0.0 : self::clamp(($this->profit_factor - 1) / 2),
            'recovery_factor' => $this->recovery_factor === null ? 0.0 : self::clamp($this->recovery_factor / 10),
            'track_record' => $days === null ? 0.0 : self::clamp($days / 728),
            'consistency' => $months->isEmpty() ? 0.0 : $months->filter(fn ($v) => $v > 0)->count() / $months->count(),
        ];
    }

    /** Computed on read; null when neither drawdown nor profit factor is known. */
    public function score(): ?int
    {
        if ($this->max_drawdown_pct === null && $this->profit_factor === null) {
            return null;
        }
        $p = $this->scoreParts();
        $w = ['return_vs_drawdown' => .30, 'drawdown' => .20, 'profit_factor' => .15, 'recovery_factor' => .15, 'track_record' => .10, 'consistency' => .10];

        return (int) round(100 * array_sum(array_map(fn ($k) => $p[$k] * $w[$k], array_keys($w))));
    }
}
