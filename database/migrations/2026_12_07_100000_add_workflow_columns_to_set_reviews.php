<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('set_reviews', function (Blueprint $table) {
            $table->string('status', 20)->default('draft')->index();
            $table->timestamp('published_at')->nullable();
            // 191 chars: unique string indexes stay under the utf8mb4 767-byte limit.
            $table->string('external_id', 191)->nullable()->unique();
            $table->json('locked_fields')->nullable();
        });

        // Visibility is unchanged: live rows become published (published_at is approximated by created_at), the rest draft.
        // slug, product_id, product_slug and is_published are untouched. Orphans are handled by the explicit
        // `set-reviews:link-published-orphans` command, not here.
        DB::table('set_reviews')->where('is_published', true)->update(['status' => 'published', 'published_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('set_reviews', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'published_at', 'external_id', 'locked_fields']);
        });
    }
};
