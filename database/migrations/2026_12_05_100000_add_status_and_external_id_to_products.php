<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('status', 20)->default('draft')->index();
            // 191 chars: unique string indexes stay under the utf8mb4 767-byte limit.
            $table->string('external_id', 191)->nullable()->unique();
        });

        // Visibility is unchanged: live rows become published, everything else draft. slug/published_at/is_active untouched.
        DB::table('products')->where('is_active', true)->update(['status' => 'published']);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'external_id']);
        });
    }
};
