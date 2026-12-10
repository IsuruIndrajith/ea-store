<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RenameXagusdPairTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_10_100000_rename_xagusd_pair_to_usdjpy.php');
    }

    public function test_renames_xagusd_row_in_place_and_redirects_the_old_url(): void
    {
        DB::table('currency_pairs')->where('slug', 'usdjpy')->update(['symbol' => 'XAGUSD', 'slug' => 'xagusd']);
        $id = DB::table('currency_pairs')->where('slug', 'xagusd')->value('id');

        $this->migration()->up();
        $this->migration()->up(); // idempotent

        $row = DB::table('currency_pairs')->where('id', $id)->first();
        $this->assertSame(['USDJPY', 'usdjpy'], [$row->symbol, $row->slug]);
        $this->assertSame(0, DB::table('currency_pairs')->where('slug', 'xagusd')->count());
        $this->assertSame('/pairs/usdjpy', DB::table('redirects')->where('from_path', '/pairs/xagusd')->value('to_path'));
    }

    public function test_leaves_both_rows_alone_when_a_usdjpy_row_already_exists(): void
    {
        DB::table('currency_pairs')->insert(['symbol' => 'XAGUSD', 'slug' => 'xagusd', 'sort_order' => 70, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->migration()->up();

        $this->assertSame(1, DB::table('currency_pairs')->where('slug', 'xagusd')->count());
        $this->assertSame(1, DB::table('currency_pairs')->where('slug', 'usdjpy')->count());
        $this->assertSame(0, DB::table('redirects')->count());
    }
}
