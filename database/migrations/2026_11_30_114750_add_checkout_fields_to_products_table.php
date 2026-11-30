<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('checkout_product_id')->nullable()->index()->after('slug');
            $table->string('checkout_variation_id')->nullable()->after('checkout_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['checkout_product_id', 'checkout_variation_id']);
        });
    }
};
