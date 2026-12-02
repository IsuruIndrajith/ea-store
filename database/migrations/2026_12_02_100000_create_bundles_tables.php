<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bundles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('hub_id')->unique();
            $t->string('type', 20)->index();
            $t->string('name');
            $t->string('slug')->unique();
            $t->text('short_description')->nullable();
            $t->longText('long_description')->nullable();
            $t->string('image_url', 500)->nullable();
            $t->boolean('is_published')->default(false);
            $t->string('meta_title')->nullable();
            $t->text('meta_description')->nullable();
            $t->unsignedInteger('price_cents')->nullable();
            $t->string('checkout_product_id', 20)->nullable();
            $t->string('checkout_variation_id', 20)->nullable();
            $t->json('locked_fields')->nullable();
            $t->timestamps();
        });

        Schema::create('bundle_product', function (Blueprint $t) {
            $t->foreignId('bundle_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position')->default(0);
            $t->unique(['bundle_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bundle_product');
        Schema::dropIfExists('bundles');
    }
};
