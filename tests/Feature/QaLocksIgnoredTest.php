<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Independent QA probes: locked_fields vs hub content, extended handling on the store() path. */
class QaLocksIgnoredTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'qa-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $o + [
            'slug' => 'qa-lock', 'name' => 'QA Lock', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900,
        ]);
    }

    private function row(array $a = []): Product
    {
        return Product::create($a + [
            'slug' => 'qa-lock', 'name' => 'QA Lock', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'status' => 'draft',
        ]);
    }

    public function test_locked_row_takes_hub_values(): void
    {
        $this->row(['meta_title' => 'old', 'short_description' => 'old', 'extended' => ['description_md' => 'old'],
            'locked_fields' => ['meta_title', 'short_description', 'extended.description_md', 'ea_categories', 'currency_pairs']]);
        $this->sync(['meta_title' => 'HUB', 'short_description' => 'HUBS', 'extended' => ['description_md' => 'HUBD'],
            'ea_categories' => ['forex-ea-mt5'], 'currency_pairs' => ['xauusd']])->assertSuccessful()->assertJsonPath('skipped_locked', []);
        $p = Product::first();
        $this->assertSame('HUB', $p->meta_title);
        $this->assertSame('HUBS', $p->short_description);
        $this->assertSame('HUBD', $p->extended['description_md']);
        $this->assertSame(['forex-ea-mt5'], $p->eaCategories()->pluck('slug')->all());
        $this->assertSame(['xauusd'], $p->currencyPairs()->pluck('slug')->all());
        // taxonomy endpoint
        $this->withToken(self::KEY)->postJson('/api/internal/products/qa-lock/taxonomy', ['ea_categories' => [], 'currency_pairs' => []])->assertSuccessful();
        $this->assertSame([], Product::first()->eaCategories()->pluck('slug')->all());
    }

    public function test_extended_without_images_key_keeps_editor_images_and_merges_keys(): void
    {
        $this->row(['extended' => ['images' => [['url' => '/images/eas/x.jpg', 'alt_text' => 'a']], 'description_md' => 'old', 'kept' => 'k']]);
        $this->sync(['extended' => ['description_md' => 'HUBD']])->assertSuccessful();
        $e = Product::first()->extended;
        $this->assertSame('/images/eas/x.jpg', $e['images'][0]['url']);
        $this->assertSame('HUBD', $e['description_md']);
        $this->assertSame('k', $e['kept']);
    }

    public function test_omitted_extended_leaves_extended_unchanged(): void
    {
        $ext = ['images' => [['url' => '/images/eas/x.jpg']], 'description_md' => 'old'];
        $this->row(['extended' => $ext]);
        $this->sync()->assertSuccessful();
        $this->assertSame($ext, Product::first()->extended);
    }

    public function test_hub_images_ignored_when_stored_images_exist_and_taken_when_none(): void
    {
        $this->row(['extended' => ['images' => [['url' => '/images/eas/x.jpg']]]]);
        $this->sync(['extended' => ['images' => [['url' => '/images/eas/hub.jpg']], 'description_md' => 'D']])->assertSuccessful();
        $e = Product::first()->extended;
        $this->assertSame('/images/eas/x.jpg', $e['images'][0]['url']);
        $this->assertSame('D', $e['description_md']);

        Product::first()->update(['extended' => ['description_md' => 'old']]);
        $this->sync(['extended' => ['images' => [['url' => '/images/eas/hub.jpg']]]])->assertSuccessful();
        $this->assertSame('/images/eas/hub.jpg', Product::first()->extended['images'][0]['url']);
    }

    public function test_fix1_create_takes_hub_extended_with_images(): void
    {
        $this->sync(['slug' => 'qa-new', 'extended' => ['images' => [['url' => '/images/eas/hub.jpg']], 'description_md' => 'D']])->assertSuccessful();
        $e = Product::where('slug', 'qa-new')->first()->extended;
        $this->assertSame('/images/eas/hub.jpg', $e['images'][0]['url']);
        $this->assertSame('D', $e['description_md']);
    }

    public function test_fix1_remote_hub_images_not_downloaded_when_stored_exist(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $this->row(['extended' => ['images' => [['url' => '/images/eas/x.jpg']]]]);
        $this->sync(['extended' => ['images' => [['url' => 'https://example.com/hub.jpg']]]])->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertSame('/images/eas/x.jpg', Product::first()->extended['images'][0]['url']);
    }

    public function test_fix1_published_product_goes_to_pending_draft_unchanged(): void
    {
        $this->row(['status' => 'published', 'meta_title' => 'live', 'extended' => ['images' => [['url' => '/images/eas/x.jpg']]]]);
        $this->sync(['meta_title' => 'HUBNEW'])->assertSuccessful();
        $this->assertSame('live', Product::first()->meta_title);
        $this->assertSame(1, \App\Models\ContentDraft::where('status', 'pending')->count());
    }
}
