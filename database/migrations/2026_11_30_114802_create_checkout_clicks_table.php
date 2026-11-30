<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_clicks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
            $table->timestamp('clicked_at')->useCurrent();
            $table->string('medium')->default('product_page');
            $table->string('referrer_path', 500)->nullable(); // path only, no domain/query (PII stripped)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_clicks');
    }
};
