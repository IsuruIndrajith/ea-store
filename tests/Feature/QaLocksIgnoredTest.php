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

    public function test_probe_extended_without_images_key_drops_editor_images_known_behaviour(): void
    {
        $this->row(['extended' => ['images' => [['url' => '/images/eas/x.jpg', 'alt_text' => 'a']], 'description_md' => 'old']]);
        $this->sync(['extended' => ['description_md' => 'HUBD']])->assertSuccessful();
        fwrite(STDERR, "\nPROBE(a) extended after sync w/o images key: ".json_encode(Product::first()->extended)."\n");
        // Characterisation: identical on dev-test 333e184 for unlocked rows; before this branch only a lock (set by Filament gallery edits) protected it.
        $this->assertArrayNotHasKey('images', Product::first()->extended ?? []);
    }

    public function test_probe_omitted_extended_nulls_extended_known_behaviour(): void
    {
        $this->row(['extended' => ['images' => [['url' => '/images/eas/x.jpg']], 'description_md' => 'old']]);
        $this->sync()->assertSuccessful();
        fwrite(STDERR, "\nPROBE(b) extended after sync omitting extended: ".json_encode(Product::first()->extended)."\n");
        // Characterisation: same on dev-test for unlocked rows.
        $this->assertNull(Product::first()->extended);
    }
}
