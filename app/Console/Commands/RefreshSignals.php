<?php

namespace App\Console\Commands;

use App\Models\ProductSignal;
use App\Services\Mql5Widget;
use Illuminate\Console\Command;

class RefreshSignals extends Command
{
    protected $signature = 'signals:refresh {--pause=2 : Seconds between requests}';

    protected $description = 'Refresh signal numbers from the official MQL5 widget (failures are logged and skipped)';

    public function handle(Mql5Widget $widget): int
    {
        $ok = $failed = 0;
        foreach (ProductSignal::orderBy('id')->get() as $i => $s) {
            if ($i > 0) {
                sleep((int) $this->option('pause'));
            }
            $widget->refresh($s) ? $ok++ : $failed++;
        }
        $this->info("Refreshed $ok, failed $failed.");

        return self::SUCCESS;
    }
}
