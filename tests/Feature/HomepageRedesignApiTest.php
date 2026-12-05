<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SetReview;
use App\Support\Mql5Scrub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageRedesignApiTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, array $o = []): Product
    {
        return Product::create($o + [
            'slug' => $slug, 'name' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'is_active' => true,
        ]);
    }

    public function test_sort_newest_orders_by_coalesce_published_created_then_id_desc_with_ties(): void
    {
        $t = now()->startOfSecond();
        $a = $this->product('a', ['created_at' => $t->copy()->subDays(10), 'published_at' => $t->copy()->subDays(1)]);
        $b = $this->product('b', ['created_at' => $t->copy()->subDays(5), 'published_at' => null]);
        $c = $this->product('c', ['created_at' => $t->copy()->subDays(5), 'published_at' => null]); // tie with b -> id desc
        $d = $this->product('d', ['is_active' => false]);
        // published_at on create is auto-set for a/b/c; force the test values
        $a->forceFill(['published_at' => $t->copy()->subDays(1)])->saveQuietly();
        Product::whereIn('id', [$b->id, $c->id])->update(['published_at' => null]);

        $slugs = fn ($r) => collect($r->json('data'))->pluck('slug')->all();
        $this->assertSame(['a', 'c', 'b'], $slugs($this->getJson('/api/products?sort=newest&page=1&per_page=10')));
        $this->assertSame(['a', 'b', 'c'], $slugs($this->getJson('/api/products')));
        $this->assertNotSame(['a', 'c', 'b'], $slugs($this->getJson('/api/products?sort=bogus')));
        $this->getJson('/api/products?sort=newest&page=1&per_page=2')->assertJsonStructure(['data', 'meta', 'links']);
        $this->assertNotContains('d', $slugs($this->getJson('/api/products?sort=newest')));
    }

    public function test_published_at_set_on_activation_and_never_by_sync(): void
    {
        $p = $this->product('x');
        $this->assertNotNull($p->fresh()->published_at);

        $off = $this->product('y', ['is_active' => false]);
        $this->assertNull($off->fresh()->published_at);
        $off->update(['status' => 'published']);
        $this->assertNotNull($off->fresh()->published_at);

        $first = $off->fresh()->published_at;
        $off->update(['status' => 'draft']);
        $off->update(['status' => 'published']);
        $this->assertEquals($first, $off->fresh()->published_at);

        config(['services.ea_store.internal_key' => 'k']);
        $this->withToken('k')->postJson('/api/internal/products/sync', [
            'slug' => 'z', 'name' => 'Z', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => false, 'published_at' => '2000-01-01 00:00:00',
        ])->assertSuccessful();
        $this->assertNull(Product::where('slug', 'z')->first()->published_at);
    }

    public function test_mql5_scrub_in_product_and_set_review_output_with_db_unchanged(): void
    {
        $m = 'https://www.mql5.com/en/market/product/1';
        $p = $this->product('m', [
            'thumbnail_url' => $m, 'vendor_url' => $m, 'myfxbook_link' => 'https://mql5.com/x',
            'description' => "See [the page]($m) and $m now. Keep https://notmql5.com/a and https://mql5.com.evil.example/b",
            'short_description' => "[s]($m)", 'meta_title' => "T $m", 'meta_description' => "[d]($m)",
            'features' => ["[f]($m)", 'ok'],
            'extended' => ['images' => [['url' => $m]], 'description_md' => "[e]($m)"],
            'set_review_data' => ['x' => "[r]($m) $m"],
        ]);
        SetReview::create([
            'slug' => 'm-set', 'product_slug' => 'm', 'h1' => "H [h]($m)", 'meta_title' => 't', 'meta_description' => "md $m",
            'focus_keyword' => 'k', 'thumbnail_url' => $m, 'is_published' => true,
            'content' => ['intro' => "[i]($m) text", 'links' => [$m]],
        ]);

        $before = Product::find($p->id)->getAttributes();
        $beforeSr = SetReview::first()->getAttributes();

        foreach (['/api/products/m', '/api/products?per_page=5'] as $url) {
            $json = $this->getJson($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('www.mql5.com', $json);
            $this->assertStringNotContainsString('https:\/\/mql5.com\/x', $json);
        }
        $d = $this->getJson('/api/products/m')->json('data');
        $this->assertNull($d['vendor_url']);
        $this->assertNull($d['myfxbook_link']);
        $this->assertNull($d['thumbnail_url']);
        $this->assertNull($d['extended']['images'][0]['url']);
        $this->assertSame('s', $d['short_description']);
        $this->assertSame(['f', 'ok'], $d['features']);
        $this->assertStringContainsString('See the page and', $d['description']);
        $this->assertStringContainsString('https://notmql5.com/a', $d['description']);
        $this->assertStringContainsString('https://mql5.com.evil.example/b', $d['description']);

        foreach (['/api/set-reviews/m-set', '/api/set-reviews'] as $url) {
            $json = $this->getJson($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('mql5.com', $json);
        }
        $sr = $this->getJson('/api/set-reviews/m-set')->json('data');
        $this->assertSame('i text', $sr['content']['intro']);
        $this->assertNull($sr['thumbnail_url']);

        $this->assertSame($before, Product::find($p->id)->getAttributes());
        $this->assertSame($beforeSr, SetReview::first()->getAttributes());
    }

    public function test_mql5_scrub_helper_ignores_lookalikes(): void
    {
        $this->assertSame('https://notmql5.com/a', Mql5Scrub::clean('https://notmql5.com/a'));
        $this->assertSame('https://mql5.com.evil.example', Mql5Scrub::clean('https://mql5.com.evil.example'));
        $this->assertNull(Mql5Scrub::clean('https://signals.mql5.com/x'));
    }

    public function test_mql5_scrub_drops_emptied_list_items_but_keeps_assoc_nulls(): void
    {
        $u = 'https://www.mql5.com/en/market/product/1';
        $this->assertSame(['Real'], Mql5Scrub::clean([$u, 'Real']));
        $this->assertSame(['a' => ['Real'], 'url' => null], Mql5Scrub::clean(['a' => [$u, 'Real'], 'url' => $u]));
    }
}
