<?php

namespace Tests\Feature;

use App\Filament\Resources\BundleResource\Pages\EditBundle;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Bundle;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QaBannerBrandBundleTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'qa-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function admin(): void
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', $o + [
            'hub_id' => 7, 'type' => 'bundle', 'name' => 'Alpha', 'slug' => 'alpha', 'items' => [],
        ]);
    }

    public function test_banner_converts_across_midnight_and_within_day(): void
    {
        $this->admin();
        $p = Product::create(['slug' => 'q', 'external_id' => 'qx', 'name' => 'Q', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'status' => 'published', 'sku' => 'T10EA-0009', 'meta_title' => 'm', 'meta_description' => 'd']);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', ['external_id' => 'qx', 'slug' => 'q', 'name' => 'Q', 'version' => 'v1',
            'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'meta_title' => 'g', 'meta_description' => 'g2'])->assertOk();
        foreach ([['2026-12-31 23:30:00', '2027-01-01 05:00'], ['2026-12-10 03:00:00', '2026-12-10 08:30']] as [$utc, $want]) {
            ContentDraft::query()->update(['created_at' => $utc]);
            Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertSee("received $want Asia/Colombo, UTC+5:30");
        }
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('2026-12-10 03:00:00', ContentDraft::first()->getRawOriginal('created_at')); // stored stays UTC
    }

    public function test_login_page_has_new_brand(): void
    {
        $html = $this->get('/admin/login')->assertOk()->getContent();
        $this->assertStringContainsString('Top10EA', $html);
        $this->assertDoesNotMatchRegularExpression('/forex ?ea ?360/i', $html);
    }

    public function test_locked_fields_set_are_ignored_hub_wins(): void
    {
        $this->sync(['short_description' => 'old', 'long_description' => 'old', 'meta_title' => 'old', 'meta_description' => 'old',
            'checkout_product_id' => '1', 'checkout_variation_id' => '2', 'price_cents' => 100])->assertOk();
        Bundle::first()->update(['locked_fields' => ['short_description', 'long_description', 'meta_title', 'meta_description',
            'checkout_product_id', 'checkout_variation_id', 'items', 'plans', 'price_cents', 'name']]);
        $r = $this->sync(['name' => 'Beta', 'short_description' => 'new', 'long_description' => 'newL', 'meta_title' => 'nm', 'meta_description' => 'nd',
            'checkout_product_id' => '11', 'checkout_variation_id' => '22', 'price_cents' => 999])->assertOk();
        $b = Bundle::first();
        $this->assertSame(['Beta', 'new', 'newL', 'nm', 'nd', '11', '22', 999],
            [$b->name, $b->short_description, $b->long_description, $b->meta_title, $b->meta_description, $b->checkout_product_id, $b->checkout_variation_id, $b->price_cents]);
        $r->assertJsonPath('skipped_locked', [])->assertJsonStructure(['skipped_items', 'skipped_locked', 'data' => ['locked_fields']]);
    }

    public function test_locked_items_and_plans_are_overwritten(): void
    {
        $p = Product::create(['slug' => 'a', 'name' => 'A', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'is_active' => true]);
        $this->sync(['type' => 'membership', 'plans' => [['label' => 'M', 'variation_id' => '5']]])->assertOk();
        Bundle::first()->update(['locked_fields' => ['items', 'plans']]);
        $this->sync(['type' => 'membership', 'plans' => [['label' => 'Y', 'variation_id' => '6', 'price_cents' => 50]],
            'items' => [['ea_slug' => 'a', 'position' => 0]]])->assertOk();
        $b = Bundle::first();
        $this->assertSame('Y', $b->plans[0]['label']);
        $this->assertSame([$p->id], $b->products->pluck('id')->all());
    }

    public function test_editor_data_survives_and_edit_does_not_lock_then_resync_overwrites(): void
    {
        $pr = Product::create(['slug' => 'a', 'name' => 'A', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'is_active' => true]);
        $this->sync(['long_description' => 'hub', 'image_url' => 'https://x.test/hub.png', 'checkout_product_id' => '1', 'items' => [['ea_slug' => 'a', 'position' => 0]]])->assertOk();
        $b = Bundle::first();
        $b->update(['is_published' => true, 'image_url' => 'https://x.test/editor.png']);
        $this->sync(['long_description' => 'hub2', 'image_url' => 'https://x.test/other.png'])->assertOk();
        $b->refresh();
        $this->assertTrue($b->is_published);
        $this->assertSame('https://x.test/editor.png', $b->image_url);
        $b->update(['image_url' => null]);
        $this->sync(['image_url' => 'https://x.test/other.png'])->assertOk();
        $this->assertSame('https://x.test/other.png', $b->fresh()->image_url);
        $this->sync(['name' => 'Gamma'])->assertOk(); // image_url absent
        $this->assertSame('https://x.test/other.png', $b->fresh()->image_url);

        $this->sync(['checkout_product_id' => '1', 'items' => [['ea_slug' => 'a', 'position' => 0]]])->assertOk();
        $this->admin();
        Livewire::test(EditBundle::class, ['record' => $b->getKey()])->fillForm(['long_description' => 'EDITOR TEXT'])->call('save')->assertHasNoFormErrors();
        $b->refresh();
        $this->assertSame('EDITOR TEXT', $b->long_description);
        $this->assertNull($b->locked_fields);
        $this->sync(['long_description' => 'hub3', 'items' => [['ea_slug' => 'a', 'position' => 0]]])->assertOk();
        $this->assertSame('hub3', $b->fresh()->long_description);
    }
}
