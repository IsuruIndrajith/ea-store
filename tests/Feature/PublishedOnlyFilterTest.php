<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublishedOnlyFilterTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, bool $isActive): Product
    {
        return Product::create([
            'name'             => $slug,
            'slug'             => $slug,
            'platform'         => 'MT5',
            'market'           => 'XAUUSD',
            'description'      => 'Test product.',
            'price_cents'      => 10000,
            'sale_price_cents' => 4999,
            'is_active'        => $isActive,
        ]);
    }

    // ─── Index (no preview bypass) ───────────────────────────────────────────

    public function test_public_catalog_excludes_inactive_products(): void
    {
        $this->product('active-ea', true);
        $this->product('hidden-ea', false);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'active-ea');
    }

    public function test_public_catalog_returns_empty_when_all_products_are_inactive(): void
    {
        $this->product('hidden-ea', false);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ─── Show with preview token ─────────────────────────────────────────────

    public function test_show_returns_inactive_product_with_correct_preview_token(): void
    {
        config(['services.ea_store.preview_secret' => 'correct-secret']);
        $this->product('hidden-ea', false);

        $this->getJson('/api/products/hidden-ea?preview_token=correct-secret')
            ->assertOk()
            ->assertJsonPath('data.slug', 'hidden-ea');
    }

    public function test_show_hides_inactive_product_with_wrong_preview_token(): void
    {
        config(['services.ea_store.preview_secret' => 'correct-secret']);
        $this->product('hidden-ea', false);

        $this->getJson('/api/products/hidden-ea?preview_token=wrong-secret')
            ->assertNotFound();
    }

    public function test_show_hides_inactive_product_with_no_token(): void
    {
        config(['services.ea_store.preview_secret' => 'correct-secret']);
        $this->product('hidden-ea', false);

        $this->getJson('/api/products/hidden-ea')
            ->assertNotFound();
    }

    public function test_empty_preview_secret_config_never_allows_inactive_product_bypass(): void
    {
        // When PREVIEW_SECRET is blank, any token value must be rejected.
        config(['services.ea_store.preview_secret' => '']);
        $this->product('hidden-ea', false);

        $this->getJson('/api/products/hidden-ea?preview_token=anything')
            ->assertNotFound();
    }
}
