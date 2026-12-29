<?php

use App\Models\EaCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ea_category_product', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(9999); // a new tool goes last
        });

        // Switched off, so an empty page is never public: an admin adds the tools, then turns "Active" on.
        EaCategory::firstOrCreate(['slug' => EaCategory::BEST_SELLING], [
            'path' => 'best-selling', 'name' => 'Best Selling', 'heading' => 'Best selling tools',
            'intro' => 'The tools Top10EA customers buy most, in order of sales.', 'sort_order' => 5, 'is_active' => false,
        ]);
    }

    public function down(): void
    {
        EaCategory::where('slug', EaCategory::BEST_SELLING)->delete();
        Schema::table('ea_category_product', fn (Blueprint $table) => $table->dropColumn('position'));
    }
};
