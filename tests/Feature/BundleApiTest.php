<?php

namespace Tests\Feature;

use App\Filament\Resources\BundleResource\Pages\EditBundle;
use App\Models\Bundle;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BundleApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function product(string $slug, bool $active = true): Product
    {
        return Product::create(['slug' => $slug, 'name' => strtoupper($slug), 'version' => 'v1', 'platform' => 'MT5',
            'market' => 'XAUUSD', 'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => $active]);
    }

    /** The token cannot publish, so the helper plays the admin: it uses the same model method as the Filament Publish action. */
    private function sync(array $o = [])
    {
        $publish = $o['is_published'] ?? true;
        unset($o['is_published']);
        $r = $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', $o + [
            'hub_id' => 1, 'type' => 'bundle', 'name' => 'Alpha', 'slug' => 'alpha',
            'long_description' => 'Hub text', 'items' => [],
        ]);
        if ($r->status() < 300) {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->save();
            Bundle::where('hub_id', $o['hub_id'] ?? 1)->first()->setPublished($publish, $admin);
        }

        return $r;
    }

    public function test_ac3_idempotent_and_slug_change_keeps_row(): void
    {
        $this->product('a');
        $this->product('b');
        $p = ['items' => [['ea_slug' => 'a', 'position' => 1], ['ea_slug' => 'b', 'position' => 0], ['ea_slug' => 'nope', 'position' => 2]]];
        $this->sync($p)->assertOk()->assertJsonPath('skipped_items', ['nope'])->assertJsonPath('data.hub_id', 1);
        $this->sync($p)->assertOk();
        $this->assertSame(1, Bundle::count());
        $this->assertSame(2, Bundle::first()->products()->count());

        $this->sync($p + ['slug' => 'alpha-2'])->assertOk();
        $this->assertSame(1, Bundle::count());
        $this->assertSame('alpha-2', Bundle::first()->slug);
        $this->withToken('bad')->postJson('/api/internal/bundles/sync', [])->assertUnauthorized();
    }

    public function test_ac4_editor_change_does_not_lock_and_hub_text_wins(): void
    {
        $this->product('a');
        $pub = ['checkout_product_id' => '1', 'items' => [['ea_slug' => 'a', 'position' => 0]]]; // published records need ID + EAs (P2FU-AC13)
        $this->sync($pub);
        $b = Bundle::first();
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
        Livewire::test(EditBundle::class, ['record' => $b->getKey()])
            ->fillForm(['long_description' => 'Editor text'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($b->fresh()->locked_fields);
        $b->update(['locked_fields' => ['long_description']]); // a legacy lock is ignored

        $this->sync($pub + ['long_description' => 'Hub v2', 'meta_title' => 'T'])->assertOk()->assertJsonPath('skipped_locked', []);
        $this->assertSame('Hub v2', $b->fresh()->long_description);
        $this->assertSame('T', $b->fresh()->meta_title);
    }

    public function test_ac5_published_only_and_wrong_type_404(): void
    {
        $this->sync();
        $this->sync(['hub_id' => 2, 'name' => 'Draft', 'slug' => 'draft', 'is_published' => false]);
        $this->sync(['hub_id' => 3, 'type' => 'membership', 'name' => 'Mem', 'slug' => 'mem']);
        $this->getJson('/api/bundles')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/bundles/draft')->assertNotFound();
        $this->getJson('/api/bundles/mem')->assertNotFound();
        $this->getJson('/api/bundles/nope')->assertNotFound();
        $this->getJson('/api/memberships/mem')->assertOk();
    }

    public function test_ac6_inactive_products_hidden_and_position_order(): void
    {
        $this->product('a');
        $this->product('b');
        $this->product('c', false);
        $this->sync(['items' => [['ea_slug' => 'a', 'position' => 2], ['ea_slug' => 'c', 'position' => 0], ['ea_slug' => 'b', 'position' => 1]]]);
        $r = $this->getJson('/api/bundles/alpha')->assertOk();
        $this->assertSame(['b', 'a'], array_column(array_column($r->json('data.items'), 'product'), 'slug'));
        $r->assertJsonPath('data.item_count', 2);
    }

    public function test_ac7_buy_url_and_no_raw_ids(): void
    {
        config(['checkout.enabled' => true, 'checkout.base_url' => 'https://shop.example.com/checkout', 'checkout.allowed_host' => 'shop.example.com']);
        $this->sync(['checkout_product_id' => '1261']);
        $this->sync(['hub_id' => 2, 'name' => 'NoId', 'slug' => 'noid']);
        $r = $this->getJson('/api/bundles/alpha')->assertOk();
        $this->assertStringContainsString('add-to-cart=1261', $r->json('data.buy_url'));
        $this->assertStringContainsString('utm_medium=bundle_page', $r->json('data.buy_url'));
        $this->assertStringNotContainsString('checkout_product_id', $r->getContent());
        $this->getJson('/api/bundles/noid')->assertJsonPath('data.buy_url', null);
    }

    public function test_ac8_price_and_image_as_is(): void
    {
        $this->sync(['price_cents' => 4900, 'image_url' => 'https://hub.example.com/i.png']);
        $this->sync(['hub_id' => 2, 'name' => 'NoPrice', 'slug' => 'noprice']);
        $this->getJson('/api/bundles/alpha')->assertJsonPath('data.price', 49)->assertJsonPath('data.image_url', 'https://hub.example.com/i.png');
        $this->getJson('/api/bundles/noprice')->assertJsonPath('data.price', null);
    }

    public function test_rev_p2_02_rejects_non_http_image_url(): void
    {
        $this->sync(['image_url' => 'javascript:alert(1)'])->assertStatus(422)->assertJsonValidationErrors('image_url');
    }

    public function test_ac13_alphabetical(): void
    {
        foreach (['Zeta', 'Alpha', 'Mid'] as $i => $n) {
            $this->sync(['hub_id' => $i + 1, 'name' => $n, 'slug' => strtolower($n)]);
        }
        $this->assertSame(['Alpha', 'Mid', 'Zeta'], array_column($this->getJson('/api/bundles')->json('data'), 'name'));
    }
}
