<?php

namespace App\Services;

use App\Models\ProductSignal;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Reads a signal's public numbers through the official MQL5 widget (no page scraping). */
class Mql5Widget
{
    private const BASE = 'https://www.mql5.com/en/signals/widget';

    /** Returns false on any failure; existing values are never touched then. */
    public function refresh(ProductSignal $s): bool
    {
        try {
            if (! $s->widget_id) {
                $r = Http::asForm()->timeout(15)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(self::BASE.'/new/signal', ['id' => $s->mql5_signal_id]);
                $wid = $r->successful() ? $r->json('id') : null;
                if (! is_string($wid) || ! preg_match('/^[A-Za-z0-9]{1,32}$/', $wid)) {
                    throw new \RuntimeException('no widget id (HTTP '.$r->status().')');
                }
                $s->widget_id = $wid;
                $s->save();
            }
            $r = Http::timeout(15)->get(self::BASE.'/signal/'.$s->widget_id);
            $d = $r->successful() ? self::parse($r->body()) : null;
            if (! $d) {
                // Dead widget: forget it so the next run creates a new one. Other values stay.
                if ($r->status() === 404 || $r->successful()) {
                    $s->forceFill(['widget_id' => null])->save();
                }
                throw new \RuntimeException('unparseable widget');
            }
            $s->forceFill($d + ['widget_fetched_at' => now()])->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('signal widget refresh failed', ['signal_row' => $s->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** @return array<string, mixed>|null null when the growth figure is missing */
    public static function parse(string $html): ?array
    {
        $num = fn (string $v): ?float => ($c = str_replace(',', '.', preg_replace('/[\s\x{00A0}]|&nbsp;/u', '', $v))) !== '' && is_numeric($c) ? (float) $c : null;
        if (! preg_match('~Growth:\s*</dt>\s*<dd[^>]*>([^<]*?)%~', $html, $g) || ($growth = $num($g[1])) === null) {
            return null;
        }
        $out = ['growth_pct' => $growth];
        if (preg_match('~Trades:\s*</dt>\s*<dd[^>]*>\s*(\d+)~', $html, $m)) {
            $out['trades'] = (int) $m[1];
        }
        if (preg_match('~<h3>\s*<span[^>]*>([^<]*)</span>(?:&nbsp;|\s)*([A-Z]{2,8})\s*</h3>~u', $html, $m) && ($e = $num($m[1])) !== null) {
            $out['equity'] = $e;
            $out['currency'] = $m[2];
        }
        if (preg_match('~type="hidden"\s+value="([\d,\s]+)"~', $html, $m)) {
            // Like the widget JS: first value is a baseline offset, trailing zeros are padding, at most 19 points.
            $pts = array_map('intval', array_values(array_filter(array_map('trim', explode(',', $m[1])), fn ($v) => $v !== '')));
            array_shift($pts);
            while ($pts && end($pts) === 0) {
                array_pop($pts);
            }
            $out['curve'] = array_slice($pts, 0, 19);
        }

        return $out;
    }
}
