<?php

namespace Tests\Feature;

use App\Filament\Resources\RedirectResource;
use App\Models\Bundle;
use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use App\Models\ProductSignal;
use App\Models\Redirect;
use App\Models\SetReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeoIndexabilityTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    private int $hub = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Migrations seed taxonomy rows; start from a clean slate.
        CurrencyPair::query()->delete();
        EaCategory::query()->update(['parent_id' => null]);
        EaCategory::query()->delete();
    }

    private function product(array $o = []): Product
    {
        return Product::create($o + [
            'slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'is_active' => true,
        ]);
    }

    private function bundle(array $o = []): Bundle
    {
        return Bundle::create($o + ['hub_id' => ++$this->hub, 'slug' => 'b1', 'name' => 'B', 'type' => 'bundle', 'is_published' => true]);
    }

    private function paths(?string $type = null): array
    {
        $rows = $this->getJson('/api/sitemap')->assertOk()->json('data');

        return collect($rows)->when($type, fn ($c) => $c->where('type', $type))->pluck('path')->values()->all();
    }

    // ---- B1 ----

    public function test_resources_expose_robots_og_image_updated_at(): void
    {
        $this->product(['og_image' => 'qa-ea/og/a.png']);
        SetReview::create(['slug' => 's1', 'product_slug' => 'qa-ea', 'is_published' => true, 'robots' => 'noindex']);
        $this->bundle();

        $p = $this->getJson('/api/products/qa-ea')->assertOk()->json('data');
        $this->assertSame('index', $p['robots']);
        $this->assertStringEndsWith('/images/eas/qa-ea/og/a.png', $p['og_image']);
        $this->assertStringStartsWith('http', $p['og_image']);
        $this->assertNotNull($p['updated_at']);

        $s = $this->getJson('/api/set-reviews/s1')->assertOk()->json('data');
        $this->assertSame('noindex', $s['robots']);
        $this->assertNull($s['og_image']);

        $b = $this->getJson('/api/bundles/b1')->assertOk()->json('data');
        $this->assertSame('index', $b['robots']);
        $this->assertNull($b['og_image']);
    }

    public function test_hub_sync_cannot_set_robots_or_og_image(): void
    {
        config(['services.ea_store.internal_key' => self::KEY]);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'slug' => 'n', 'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'robots' => 'noindex', 'og_image' => 'x.png',
        ])->assertCreated();
        $p = Product::where('slug', 'n')->first();
        $this->assertSame('index', $p->robots);
        $this->assertNull($p->og_image);
    }

    public function test_meta_is_overwritten_by_sync_even_when_locked_fields_is_set(): void
    {
        config(['services.ea_store.internal_key' => self::KEY]);
        $this->product(['status' => 'draft', 'meta_title' => 'Editor title', 'meta_description' => 'Editor desc', 'locked_fields' => ['meta_title']]);
        $sync = fn () => $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'meta_title' => 'Hub title', 'meta_description' => 'Hub desc',
        ]);
        $r = $sync()->assertOk();
        $p = Product::first();
        $this->assertSame('Hub title', $p->meta_title);
        $this->assertSame('Hub desc', $p->meta_description);
        $this->assertNotContains('meta_title', $r->json('skipped_locked'));
    }

    // ---- B3 ----

    public function test_redirects_api_lists_active_only_and_normalises(): void
    {
        Redirect::create(['from_path' => '/Old-ea/?x=1', 'to_path' => 'product/x']);
        Redirect::create(['from_path' => '/off', 'to_path' => '/product/y', 'status_code' => 302, 'is_active' => false]);
        Redirect::create(['from_path' => '/tmp', 'to_path' => '/product/z', 'status_code' => 302]);

        $json = $this->getJson('/api/redirects')->assertOk()->json();
        $this->assertSame([
            ['from' => '/Old-ea', 'to' => '/product/x', 'status' => 301],
            ['from' => '/tmp', 'to' => '/product/z', 'status' => 302],
        ], $json['data']);
    }

    /** @dataProvider badRedirects */
    public function test_redirect_validation_rejects(array $attrs, string $field): void
    {
        Redirect::create(['from_path' => '/a', 'to_path' => '/b']);
        Redirect::create(['from_path' => '/b', 'to_path' => '/c']);
        try {
            Redirect::create($attrs);
            $this->fail('accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public static function badRedirects(): array
    {
        return [
            'self' => [['from_path' => '/x', 'to_path' => '/x/'], 'to_path'],
            'self absolute' => [['from_path' => '/x', 'to_path' => 'https://localhost:8080/x'], 'to_path'],
            'loop through chain' => [['from_path' => '/c', 'to_path' => '/a'], 'to_path'],
            'direct loop' => [['from_path' => '/c', 'to_path' => '/b'], 'to_path'],
            'duplicate' => [['from_path' => '/a/', 'to_path' => '/z'], 'from_path'],
            'root' => [['from_path' => '/', 'to_path' => '/z'], 'from_path'],
            'sitemap' => [['from_path' => '/sitemap.xml', 'to_path' => '/z'], 'from_path'],
            'robots' => [['from_path' => '/robots.txt', 'to_path' => '/z'], 'from_path'],
            'api' => [['from_path' => '/api/x', 'to_path' => '/z'], 'from_path'],
            'admin' => [['from_path' => '/admin', 'to_path' => '/z'], 'from_path'],
            'foreign host' => [['from_path' => '/y', 'to_path' => 'https://evil.example/x'], 'to_path'],
            'backslash' => [['from_path' => '/y', 'to_path' => '/\evil.com'], 'to_path'],
            'double slash' => [['from_path' => '/y', 'to_path' => '//evil.com'], 'to_path'],
            'crlf' => [['from_path' => '/y', 'to_path' => '/z
X: 1'], 'to_path'],
            'control char' => [['from_path' => '/y', 'to_path' => '/z'], 'to_path'],
            'from too long' => [['from_path' => '/'.str_repeat('a', 200), 'to_path' => '/z'], 'from_path'],
            'bad status' => [['from_path' => '/y', 'to_path' => '/z', 'status_code' => 307], 'status_code'],
        ];
    }

    public function test_redirect_allows_frontend_host_and_edit_of_self(): void
    {
        $r = Redirect::create(['from_path' => '/y', 'to_path' => 'http://localhost:8080/product/x']);
        $r->update(['status_code' => 302]);
        $this->assertSame(302, $r->fresh()->status_code);
    }

    public function test_redirect_resource_is_admin_only(): void
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => false])->save();
        $this->actingAs($u);
        $this->assertFalse(RedirectResource::canViewAny());
        $u->forceFill(['is_admin' => true])->save();
        $this->assertTrue(RedirectResource::canViewAny());
    }

    // ---- B4 ----

    public function test_robots_txt_and_noindex_header(): void
    {
        $txt = file_get_contents(public_path('robots.txt'));
        $this->assertStringContainsString('Disallow: /api/', $txt);
        $this->assertStringContainsString('Disallow: /admin', $txt);

        $this->getJson('/api/redirects')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getJson('/api/nope')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/admin/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertNull($this->get('/images/eas/none.png')->headers->get('X-Robots-Tag'));
    }

    // ---- B2 ----

    public function test_sitemap_includes_all_indexable_types_with_dates(): void
    {
        $p = $this->product();
        SetReview::create(['slug' => 'a set', 'product_slug' => 'qa-ea', 'is_published' => true]);
        $this->bundle();
        $this->bundle(['slug' => 'm1', 'type' => 'membership']);
        $parent = EaCategory::create(['slug' => 'scalping', 'path' => 'scalping', 'name' => 'S']);
        EaCategory::create(['slug' => 'gold', 'path' => 'scalping/gold', 'name' => 'G', 'parent_id' => $parent->id]);
        CurrencyPair::create(['slug' => 'eurusd', 'symbol' => 'EURUSD']);
        $p->currencyPairs()->attach(CurrencyPair::create(['slug' => 'xauusd', 'symbol' => 'XAUUSD'])->id);

        $json = $this->getJson('/api/sitemap')->assertOk()->json();
        $this->assertSame([
            ['type' => 'bundle', 'path' => '/ea-bundles/b1'],
            ['type' => 'currency_pair', 'path' => '/pairs/eurusd'], // empty listing is indexed (OQ4)
            ['type' => 'currency_pair', 'path' => '/pairs/xauusd'],
            ['type' => 'ea_category', 'path' => '/scalping/gold'], // empty leaf included; parent excluded
            ['type' => 'membership', 'path' => '/memberships/m1'],
            ['type' => 'product', 'path' => '/product/qa-ea'],
            ['type' => 'set_review', 'path' => '/setting-reviews/a%20set'],
        ], collect($json['data'])->map(fn ($r) => ['type' => $r['type'], 'path' => $r['path']])->all());
        $this->assertSame(7, $json['meta']['total']);
        foreach ($json['data'] as $row) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $row['updated_at']);
        }
    }

    public function test_sitemap_lists_signal_learn_more_pages_for_primary_indexable_products(): void
    {
        $sig = fn (Product $p, int $id, bool $primary = true) => ProductSignal::create(['product_id' => $p->id, 'mql5_signal_id' => $id, 'is_primary' => $primary]);
        $sig($this->product(), 1);
        $sig($this->product(['slug' => 'two', 'name' => 'Two']), 2, false);
        $sig($this->product(['slug' => 'draft', 'is_active' => false]), 3);
        $sig($this->product(['slug' => 'noidx', 'robots' => 'noindex']), 4);

        $this->assertSame(['/live-signal-ea/qa-ea'], $this->paths('signal_ranking'));
    }

    public function test_sitemap_excludes_unpublished_inactive_and_noindex(): void
    {
        $this->product(['slug' => 'draft', 'is_active' => false]);
        $this->product(['slug' => 'noidx', 'robots' => 'noindex']);
        SetReview::create(['slug' => 'sr-draft', 'product_slug' => 'x', 'is_published' => false]);
        SetReview::create(['slug' => 'sr-noidx', 'product_slug' => 'x', 'is_published' => true, 'robots' => 'noindex']);
        $this->bundle(['slug' => 'b-draft', 'is_published' => false]);
        $this->bundle(['slug' => 'b-noidx', 'robots' => 'noindex']);
        $this->bundle(['slug' => 'm-draft', 'type' => 'membership', 'is_published' => false]);
        $this->bundle(['slug' => 'm-noidx', 'type' => 'membership', 'robots' => 'noindex']);
        EaCategory::create(['slug' => 'off', 'path' => 'off', 'name' => 'Off', 'is_active' => false]);
        CurrencyPair::create(['slug' => 'gbpusd', 'symbol' => 'GBPUSD', 'is_active' => false]);

        $this->assertSame([], $this->paths());
    }

    public function test_listing_date_follows_newest_active_product(): void
    {
        $pair = CurrencyPair::create(['slug' => 'xauusd', 'symbol' => 'XAUUSD']);
        $p = $this->product();
        $pair->products()->attach($p->id);
        $p->forceFill(['updated_at' => now()->addDay()])->saveQuietly();

        $row = collect($this->getJson('/api/sitemap')->json('data'))->firstWhere('type', 'currency_pair');
        $this->assertSame($p->fresh()->updated_at->toIso8601String(), $row['updated_at']);
    }

    public function test_sitemap_survives_null_timestamps_and_no_products(): void
    {
        DB::table('currency_pairs')->insert(['slug' => 'nullpair', 'symbol' => 'NULLPAIR', 'is_active' => true]);

        $row = collect($this->getJson('/api/sitemap')->assertOk()->json('data'))->firstWhere('path', '/pairs/nullpair');
        $this->assertNull($row['updated_at']);
    }
}
