<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// The sixth seeded pair is USDJPY, not XAGUSD. Product links follow the row id, so they are kept.
// ea-hub matches pairs by slug and runs the same rename; deploy both before the next publish.
return new class extends Migration
{
    public function up(): void
    {
        $old = DB::table('currency_pairs')->where('slug', 'xagusd')->first();
        if (! $old) {
            return;
        }
        if (DB::table('currency_pairs')->where('id', '!=', $old->id)->where(fn ($q) => $q->where('slug', 'usdjpy')->orWhere('symbol', 'USDJPY'))->exists()) {
            // shortcut: a separate usdjpy row already exists (e.g. created by a sync); merge the two by hand in Filament.
            Log::warning('currency pair xagusd not renamed: a usdjpy row already exists');

            return;
        }
        DB::table('currency_pairs')->where('id', $old->id)->update(['symbol' => 'USDJPY', 'slug' => 'usdjpy', 'updated_at' => now()]);
        DB::table('redirects')->updateOrInsert(
            ['from_path' => '/pairs/xagusd'],
            ['to_path' => '/pairs/usdjpy', 'status_code' => 301, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        DB::table('redirects')->where('from_path', '/pairs/xagusd')->where('to_path', '/pairs/usdjpy')->delete();
        if (! DB::table('currency_pairs')->where('slug', 'xagusd')->exists()) {
            DB::table('currency_pairs')->where('slug', 'usdjpy')->update(['symbol' => 'XAGUSD', 'slug' => 'xagusd', 'updated_at' => now()]);
        }
    }
};
