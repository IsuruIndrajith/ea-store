<?php

namespace Tests\Feature;

use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use App\Support\TaxonomySeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TaxonomyApiTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, array $attrs = []): Product
    {
        return Product::create($attrs + [
            'name' => $slug, 'slug' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 10000, 'sale_price_cents' => 5000, 'is_active' => true,
        ]);
    }

    private function tag(Product $p, array $cats = [], array $pairs = []): void
    {
        $p->eaCategories()->sync(EaCategory::whereIn('slug', $cats)->pluck('id'));
        $p->currencyPairs()->sync(CurrencyPair::whereIn('slug', $pairs)->pluck('id'));
    }

    // ─── P1-AC12 seed ────────────────────────────────────────────────────────

    public function test_ac12_migration_seeds_12_categories_and_6_pairs_once_and_does_not_rename_back(): void
    {
        $this->assertSame(12, EaCategory::count());
        $this->assertSame(6, CurrencyPair::count());
        $this->assertSame(EaCategory::where('slug', 'forex-ea')->value('id'), EaCategory::where('slug', 'forex-ea-mt5')->value('parent_id'));

        EaCategory::where('slug', 'source-code')->update(['name' => 'Source Code EA', 'is_active' => false]);
        TaxonomySeed::run();
        Artisan::call('migrate');

        $this->assertSame(12, EaCategory::count());
        $this->assertSame(6, CurrencyPair::count());
        $this->assertDatabaseHas('ea_categories', ['slug' => 'source-code', 'name' => 'Source Code EA', 'is_active' => false]);
    }

    // ─── P1-AC24 reserved slugs ──────────────────────────────────────────────

    public function test_ac24_reserved_slug_or_first_path_segment_is_rejected_at_model_level(): void
    {
        foreach (['tools', 'shop', 'admin'] as $bad) {
            try {
                EaCategory::create(['slug' => $bad, 'path' => 'x-'.$bad, 'name' => 'x']);
                $this->fail("slug $bad accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('slug', $e->errors());
            }
        }
        try {
            EaCategory::create(['slug' => 'fine-slug', 'path' => 'pairs/xx', 'name' => 'x']);
            $this->fail('reserved path segment accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('path', $e->errors());
        }
        $this->expectException(ValidationException::class);
        CurrencyPair::create(['slug' => 'blog', 'symbol' => 'BLOG']);
    }

    // ─── P1-AC14 / AC17 products listing ─────────────────────────────────────

    public function test_ac14_products_without_taxonomy_are_unchanged_in_list_and_detail(): void
    {
        $this->product('legacy-ea');

        $this->getJson('/api/products')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'legacy-ea')
            ->assertJsonPath('data.0.ea_categories', [])
            ->assertJsonPath('data.0.currency_pairs', [])
            ->assertJsonStructure(['data' => [['id', 'slug', 'name', 'categories', 'price', 'buy_url', 'is_purchasable']]])
            ->assertJsonMissingPath('links')->assertJsonMissingPath('meta')->assertJsonMissingPath('data.0.locked_fields');
        $this->getJson('/api/products/legacy-ea')->assertOk()->assertJsonPath('data.ea_categories', []);
    }

    public function test_ac17_pagination_is_opt_in_and_per_page_is_clamped(): void
    {
        foreach (range(1, 60) as $i) {
            $this->product("ea-$i");
        }

        $this->assertCount(60, $this->getJson('/api/products')->json('data'));

        $r = $this->getJson('/api/products?page=1&per_page=2')->assertOk();
        $this->assertCount(2, $r->json('data'));
        $this->assertSame(1, $r->json('meta.current_page'));
        $this->assertSame(30, $r->json('meta.last_page'));
        $this->assertSame(60, $r->json('meta.total'));

        $this->assertCount(48, $this->getJson('/api/products?per_page=1000')->json('data'));
        $this->assertCount(24, $this->getJson('/api/products?page=1')->json('data'));
        $this->assertSame([], $this->getJson('/api/products?page=99&per_page=48')->json('data'));
    }

    public function test_filters_and_sort(): void
    {
        $a = $this->product('alpha-gold', ['platform' => 'MT4', 'sale_price_cents' => 3000, 'reviews' => 5]);
        $b = $this->product('beta-euro', ['platform' => 'MT5', 'sale_price_cents' => 9000, 'reviews' => 50]);
        $this->tag($a, ['forex-ea-mt4'], ['xauusd']);
        $this->tag($b, ['forex-ea-mt5'], ['eurusd']);

        $slugs = fn (string $qs) => collect($this->getJson("/api/products?$qs")->assertOk()->json('data'))->pluck('slug')->all();

        $this->assertSame(['beta-euro'], $slugs('ea_category=forex-ea-mt5'));
        $this->assertSame(['alpha-gold'], $slugs('currency_pair=xauusd'));
        $this->assertSame([], $slugs('ea_category=forex-ea'), 'group slug matches nothing');
        $this->assertSame([], $slugs('ea_category=nope'));
        $this->assertSame(['alpha-gold'], $slugs('platform=mt4'));
        $this->assertSame(['beta-euro'], $slugs('q=EURO'));
        $this->assertSame([], $slugs('q=%25'), 'LIKE wildcards are escaped');
        $this->assertSame(['beta-euro', 'alpha-gold'], $slugs('sort=popular'));
        $this->assertSame(['alpha-gold', 'beta-euro'], $slugs('sort=price-asc'));
        $this->assertSame(['beta-euro', 'alpha-gold'], $slugs('sort=price-desc'));
        $this->assertSame(['alpha-gold'], $slugs('ea_category=forex-ea-mt4&currency_pair=xauusd&sort=price-asc'));
    }

    // ─── P1-AC18 unpublished never shown ─────────────────────────────────────

    public function test_ac18_inactive_product_is_hidden_everywhere_and_not_counted(): void
    {
        $live = $this->product('live-ea');
        $hidden = $this->product('hidden-ea', ['is_active' => false]);
        $this->tag($live, ['forex-ea-mt5'], ['xauusd']);
        $this->tag($hidden, ['forex-ea-mt5'], ['xauusd']);

        foreach (['', '?ea_category=forex-ea-mt5', '?currency_pair=xauusd', '?page=1'] as $qs) {
            $this->assertSame(['live-ea'], collect($this->getJson("/api/products$qs")->json('data'))->pluck('slug')->unique()->all());
        }
        $this->getJson('/api/products/hidden-ea')->assertNotFound();

        $cats = collect($this->getJson('/api/ea-categories')->assertOk()->json('data'))->keyBy('slug');
        $this->assertSame(1, $cats['forex-ea-mt5']['product_count']);
        $this->assertSame(1, $cats['forex-ea']['product_count']);
        $this->assertSame(0, $cats['forex-ea-mt4']['product_count']);
        $this->assertSame(1, collect($this->getJson('/api/currency-pairs')->json('data'))->firstWhere('slug', 'xauusd')['product_count']);
    }

    // ─── new endpoints ───────────────────────────────────────────────────────

    public function test_ea_categories_endpoint_shape_order_and_inactive_hidden(): void
    {
        EaCategory::where('slug', 'source-code')->update(['is_active' => false]);

        $data = $this->getJson('/api/ea-categories')->assertOk()->json('data');

        $this->assertCount(11, $data);
        $this->assertSame('forex-ea', $data[0]['slug']);
        $this->assertNull($data[0]['parent_slug']);
        $this->assertSame('forex-ea', $data[1]['parent_slug']);
        $this->assertSame(
            ['slug', 'path', 'name', 'parent_slug', 'heading', 'intro', 'meta_title', 'meta_description', 'sort_order', 'product_count'],
            array_keys($data[0])
        );
        $this->assertNotContains('source-code', array_column($data, 'slug'));
    }

    public function test_currency_pairs_endpoint_shape(): void
    {
        CurrencyPair::where('slug', 'audcad')->update(['is_active' => false]);

        $data = $this->getJson('/api/currency-pairs')->assertOk()->json('data');

        $this->assertSame(['xauusd', 'btcusd', 'eurusd', 'gbpusd', 'xagusd'], array_column($data, 'slug'));
        $this->assertSame(['slug', 'symbol', 'heading', 'intro', 'meta_title', 'meta_description', 'sort_order', 'product_count'], array_keys($data[0]));
    }

    public function test_inactive_taxonomy_row_is_not_in_product_fields_or_filter(): void
    {
        $p = $this->product('ea-x');
        $this->tag($p, ['forex-ea-mt5'], ['xauusd']);
        EaCategory::where('slug', 'forex-ea-mt5')->update(['is_active' => false]);

        $this->getJson('/api/products/ea-x')->assertJsonPath('data.ea_categories', [])->assertJsonPath('data.currency_pairs', ['xauusd']);
        $this->assertSame([], $this->getJson('/api/products?ea_category=forex-ea-mt5')->json('data'));
    }

    public function test_bug1_taxonomy_endpoint_caps_slug_lists_at_100(): void
    {
        config(['services.ea_store.internal_key' => 'k']);
        $this->product('cap-ea');
        $slugs = fn (int $n) => array_map(fn ($i) => "bulk-$i", range(1, $n));

        foreach (['ea_categories', 'currency_pairs'] as $key) {
            $this->withToken('k')->postJson('/api/internal/products/cap-ea/taxonomy', [$key => $slugs(101)])
                ->assertStatus(422)->assertJsonValidationErrors($key);
        }
        $this->assertSame(0, EaCategory::where('slug', 'like', 'bulk-%')->count());
        $this->assertSame(0, CurrencyPair::where('slug', 'like', 'bulk-%')->count());

        $this->withToken('k')->postJson('/api/internal/products/cap-ea/taxonomy', ['ea_categories' => $slugs(100)])->assertSuccessful();
    }

    public function test_bug3_array_query_params_never_500_and_are_ignored(): void
    {
        $this->product('arr-ea');
        $all = $this->getJson('/api/products')->assertOk()->json('data');

        foreach (['ea_category', 'currency_pair', 'q', 'platform', 'sort', 'page', 'per_page'] as $k) {
            $this->getJson("/api/products?{$k}[]=x")->assertOk()->assertJsonCount(count($all), 'data');
        }
        $this->getJson('/api/products?q[a][b]=x&ea_category[]=a&per_page[]=1')->assertOk();
    }
}
