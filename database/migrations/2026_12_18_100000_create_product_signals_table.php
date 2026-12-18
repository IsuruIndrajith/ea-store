<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_signals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('mql5_signal_id');
            $t->boolean('is_primary')->default(false);
            // Filled by signals:refresh from the official widget.
            $t->string('widget_id', 32)->nullable();
            $t->decimal('growth_pct', 12, 2)->nullable();
            $t->unsignedInteger('trades')->nullable();
            $t->decimal('equity', 14, 2)->nullable();
            $t->string('currency', 8)->nullable();
            $t->json('curve')->nullable();
            $t->timestamp('widget_fetched_at')->nullable();
            // Entered by editors.
            foreach (['monthly_gain_pct', 'max_drawdown_pct', 'profit_factor', 'recovery_factor', 'win_rate_pct', 'sharpe', 'trades_per_week', 'avg_holding_hours', 'long_pct'] as $c) {
                $t->decimal($c, 10, 2)->nullable();
            }
            $t->unsignedInteger('weeks')->nullable();
            $t->json('symbols')->nullable();
            $t->json('monthly_returns')->nullable();
            $t->timestamp('stats_updated_at')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'mql5_signal_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_signals');
    }
};
