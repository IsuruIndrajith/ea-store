<?php

use App\Support\TaxonomySeed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ea_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('ea_categories')->nullOnDelete();
            $table->string('slug')->unique();
            $table->string('path')->unique();
            $table->string('name');
            $table->string('heading')->nullable();
            $table->text('intro')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('currency_pairs', function (Blueprint $table) {
            $table->id();
            $table->string('symbol')->unique();
            $table->string('slug')->unique();
            $table->string('heading')->nullable();
            $table->text('intro')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ea_category_product', function (Blueprint $table) {
            $table->foreignId('ea_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['ea_category_id', 'product_id']);
        });

        Schema::create('currency_pair_product', function (Blueprint $table) {
            $table->foreignId('currency_pair_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['currency_pair_id', 'product_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->json('locked_fields')->nullable();
        });

        TaxonomySeed::run();
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('locked_fields');
        });
        Schema::dropIfExists('currency_pair_product');
        Schema::dropIfExists('ea_category_product');
        Schema::dropIfExists('currency_pairs');
        Schema::dropIfExists('ea_categories');
    }
};
