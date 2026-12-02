<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundles', function (Blueprint $t) {
            $t->json('plans')->nullable();
            $t->json('skipped_items')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bundles', function (Blueprint $t) {
            $t->dropColumn(['plans', 'skipped_items']);
        });
    }
};
