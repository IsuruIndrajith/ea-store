<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MONEY = ['profit', 'balance', 'initial_deposit', 'deposits', 'withdrawals'];

    private const PERCENT = ['algo_trading_pct', 'max_deposit_load_pct', 'trading_activity_pct'];

    public function up(): void
    {
        Schema::table('product_signals', function (Blueprint $t) {
            $t->json('growth_history')->nullable();
            foreach (self::MONEY as $c) {
                $t->decimal($c, 14, 2)->nullable();
            }
            foreach (self::PERCENT as $c) {
                $t->decimal($c, 10, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_signals', fn (Blueprint $t) => $t->dropColumn(['growth_history', ...self::MONEY, ...self::PERCENT]));
    }
};
