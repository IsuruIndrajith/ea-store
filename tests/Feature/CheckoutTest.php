<?php

namespace Tests\Feature;

use App\Models\CheckoutClick;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_KEY = 'test-internal-key-checkout';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::INTERNAL_KEY]);
    }

    private function makeProduct(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Test EA',
            'slug' => 'test-ea',
            'version' => 'v1.0',
            'platform' => 'MT5',
            'price_cents' => 4900,
            'sale_price_cents' => 4900,
            'is_active' => true,
            'market' => 'XAUUSD',
        ], $attrs));
    }

    // ─── Sync: checkout fields not overwritten when omitted ───────────────────

    public function test_sync_omitting_checkout_product_id_does_not_clear_existing_value(): void
    {
        $this->makeProduct(['slug' => 'gold-ea', 'checkout_product_id' => '1261']);

        $this->withToken(self::INTERNAL_KEY)
            ->postJson('/api/internal/products/sync', [
                'slug' => 'gold-ea',
                'name' => 'Gold EA Updated',
                'version' => 'v1.1',
                'platform' => 'MT5',
                'market' => 'XAUUSD',
                'price_cents' => 4900,
                'sale_price_cents' => 4900,
                // checkout_product_id intentionally omitted — existing value must be preserved
            ]);

        $this->assertDatabaseHas('products', [
            'slug' => 'gold-ea',
            'checkout_product_id' => '1261',
        ]);
    }

    public function test_sync_explicit_null_clears_checkout_product_id(): void
    {
        $this->makeProduct(['slug' => 'gold-ea', 'checkout_product_id' => '1261', 'status' => 'draft']);

        $this->withToken(self::INTERNAL_KEY)
            ->postJson('/api/internal/products/sync', [
                'slug' => 'gold-ea',
                'name' => 'Gold EA',
                'version' => 'v1.0',
                'platform' => 'MT5',
                'market' => 'XAUUSD',
                'price_cents' => 4900,
                'sale_price_cents' => 4900,
                'checkout_product_id' => null,
            ]);

        $this->assertDatabaseHas('products', [
            'slug' => 'gold-ea',
            'checkout_product_id' => null,
        ]);
    }

    // ─── ProductResource: buy_url present, raw ID absent ─────────────────────

    public function test_product_resource_includes_buy_url_when_checkout_id_set(): void
    {
        $this->makeProduct(['checkout_product_id' => '1261']);

        $response = $this->getJson('/api/products/test-ea');

        $response->assertOk();
        $response->assertJsonPath('data.buy_url', fn ($url) => str_contains($url, 'add-to-cart=1261'));
        $response->assertJsonMissingPath('data.checkout_product_id');
        $response->assertJsonMissingPath('data.checkout_variation_id');
    }

    public function test_product_resource_buy_url_is_null_when_no_checkout_id(): void
    {
        $this->makeProduct(['checkout_product_id' => null]);

        $response = $this->getJson('/api/products/test-ea');

        $response->assertOk();
        $response->assertJsonPath('data.buy_url', null);
    }

    // ─── Click endpoint ───────────────────────────────────────────────────────

    public function test_buy_click_stores_click_and_returns_204(): void
    {
        $this->makeProduct();

        $response = $this->postJson('/api/products/test-ea/buy-click', ['medium' => 'product_page']);

        $response->assertNoContent();
        $this->assertDatabaseHas('checkout_clicks', ['medium' => 'product_page']);
        $this->assertSame(1, CheckoutClick::count());
    }

    public function test_buy_click_defaults_to_product_page_medium(): void
    {
        $this->makeProduct();

        $this->postJson('/api/products/test-ea/buy-click', []);

        $this->assertDatabaseHas('checkout_clicks', ['medium' => 'product_page']);
    }

    public function test_buy_click_returns_404_for_unknown_slug(): void
    {
        $this->postJson('/api/products/does-not-exist/buy-click', [])->assertNotFound();
    }

    public function test_buy_click_returns_422_for_invalid_medium(): void
    {
        $this->makeProduct();

        $this->postJson('/api/products/test-ea/buy-click', ['medium' => 'homepage'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['medium']);
    }

    public function test_buy_click_throttle_returns_429_after_limit(): void
    {
        $this->makeProduct();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/products/test-ea/buy-click', []);
        }

        $this->postJson('/api/products/test-ea/buy-click', [])->assertTooManyRequests();
    }
}
