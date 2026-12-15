<?php

namespace Tests\Feature;

use App\Filament\Resources\BundleResource;
use App\Filament\Resources\BundleResource\Pages\EditBundle;
use App\Filament\Resources\BundleResource\Pages\ListBundles;
use App\Models\Bundle;
use App\Models\Product;
use App\Models\SetReview;
use App\Models\User;
use App\Services\CheckoutUrlBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

class BundleFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'checkout.enabled' => true,
            'checkout.base_url' => 'https://shop.example.com/checkout', 'checkout.allowed_host' => 'shop.example.com']);
    }

    private function product(string $slug, array $o = []): Product
    {
        return Product::create($o + ['slug' => $slug, 'name' => strtoupper($slug), 'version' => 'v1', 'platform' => 'MT5',
            'market' => 'XAUUSD', 'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => true]);
    }

    /** The token cannot publish, so the helper plays the admin: it uses the same model method as the Filament Publish action. */
    private function sync(array $o = [])
    {
        $publish = $o['is_published'] ?? true;
        unset($o['is_published']);
        $r = $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', $o + [
            'hub_id' => 1, 'type' => 'bundle', 'name' => 'Alpha', 'slug' => 'alpha', 'items' => [],
        ]);
        if ($r->status() < 300) {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->save();
            Bundle::where('hub_id', $o['hub_id'] ?? 1)->first()->setPublished($publish, $admin);
        }

        return $r;
    }

    private function items(string ...$slugs): array
    {
        return array_map(fn ($s, $i) => ['ea_slug' => $s, 'position' => $i], $slugs, array_keys($slugs));
    }

    private function admin(): void
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
    }

    public function test_ac4_non_numeric_ids_422(): void
    {
        $this->sync(['checkout_product_id' => '12a'])->assertStatus(422);
        $this->sync(['checkout_variation_id' => 'x1'])->assertStatus(422);
        $this->sync(['type' => 'membership', 'plans' => [['label' => 'M', 'variation_id' => '1.5']]])->assertStatus(422);
        $this->assertSame(0, Bundle::count());
    }

    public function test_ac4_store_form_rejects_non_numeric(): void
    {
        $this->sync(['checkout_product_id' => '1261']);
        $this->admin();
        Livewire::test(EditBundle::class, ['record' => Bundle::first()->getKey()])
            ->fillForm(['checkout_product_id' => '12a', 'checkout_variation_id' => 'x1'])->call('save')
            ->assertHasFormErrors(['checkout_product_id', 'checkout_variation_id']);
        $this->assertSame('1261', Bundle::first()->checkout_product_id);
    }

    public function test_ac1_labels_and_helpers(): void
    {
        $this->sync(['type' => 'membership', 'name' => 'M', 'slug' => 'm']);
        $this->admin();
        Livewire::test(EditBundle::class, ['record' => Bundle::first()->getKey()])
            ->assertSee('bestforextool product ID')->assertSee('bestforextool variation ID (optional)')
            ->assertSee('Included EAs')->assertSee('Pick the EAs that come with this membership.')
            ->assertSee('The product ID of this bundle/membership on bestforextool.com. In wp-admin go to Products, hover the product and read the ID.')
            ->assertSee('Plans')->assertSee('One row per option the buyer can choose, for example 1 month and 1 year. The first plan is selected by default.')
            ->assertSee('Only for products with options, such as a 1-month / 1-year membership. Leave empty for simple products.');
    }

    public function test_ac10_unknown_eas_stored_logged_badge_and_cleared(): void
    {
        $this->product('known');
        Log::spy();
        $this->sync(['items' => $this->items('known', 'missing-ea')])->assertOk()->assertJsonPath('skipped_items', ['missing-ea']);
        Log::shouldHaveReceived('warning')->once()->with('bundle sync: unknown EAs', \Mockery::type('array'));
        $b = Bundle::first();
        $this->assertSame(['missing-ea'], $b->skipped_items);
        $this->admin();
        Livewire::test(ListBundles::class)->assertSee('Unknown EAs: 1');
        Livewire::test(EditBundle::class, ['record' => $b->getKey()])->assertSee('missing-ea');

        $this->sync(['items' => $this->items('known')])->assertOk();
        $this->assertSame([], $b->fresh()->skipped_items);
        Livewire::test(ListBundles::class)->assertDontSee('Unknown EAs');
    }

    public function test_ac11_ac12_editor_saves_never_lock_and_hub_wins_on_resync(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $this->sync(['type' => 'membership', 'checkout_product_id' => '1261', 'checkout_variation_id' => '2001',
            'items' => $this->items('a', 'b'), 'plans' => [['label' => '1 month', 'variation_id' => '2001', 'price_cents' => 1900]]])->assertOk();
        $bundle = Bundle::first();
        $this->admin();
        // no change = no lock
        Livewire::test(EditBundle::class, ['record' => $bundle->getKey()])->call('save')->assertHasNoFormErrors();
        $this->assertNull($bundle->fresh()->locked_fields);

        Livewire::test(EditBundle::class, ['record' => $bundle->getKey()])->fillForm([
            'checkout_product_id' => '2222', 'checkout_variation_id' => '3001',
            'item_rows' => [['product_id' => $b->id], ['product_id' => $a->id]],
            'plans' => [['label' => '1 year', 'variation_id' => '2002', 'price' => 190]],
        ])->call('save')->assertHasNoFormErrors();
        $fresh = $bundle->fresh();
        $this->assertNull($fresh->locked_fields);
        $this->assertSame([$b->id, $a->id], $fresh->products->pluck('id')->all());
        $this->assertSame([['label' => '1 year', 'variation_id' => '2002', 'price_cents' => 19000]], $fresh->plans);

        $r = $this->sync(['type' => 'membership', 'name' => 'Renamed', 'checkout_product_id' => '9', 'checkout_variation_id' => '9',
            'items' => $this->items('a', 'ghost'), 'plans' => [['label' => 'x', 'variation_id' => '9', 'price_cents' => null]]])->assertOk();
        $this->assertSame([], $r->json('skipped_locked'));
        $r->assertJsonPath('skipped_items', ['ghost']);
        $fresh = $bundle->fresh();
        $this->assertSame('9', $fresh->checkout_product_id);
        $this->assertSame([$a->id], $fresh->products->pluck('id')->all());
        $this->assertSame('x', $fresh->plans[0]['label']);
        $this->assertSame('Renamed', $fresh->name);

        // Even a legacy locked_fields value is ignored.
        $bundle->update(['locked_fields' => ['checkout_product_id', 'items']]);
        $this->sync(['type' => 'membership', 'checkout_product_id' => '7'])->assertOk()->assertJsonPath('skipped_locked', []);
        $this->assertSame('7', $bundle->fresh()->checkout_product_id);
    }

    public function test_editor_only_data_survives_a_resync(): void
    {
        $this->product('a');
        $this->sync(['items' => $this->items('a'), 'checkout_product_id' => '1', 'short_description' => 'Hub'])->assertOk();
        $bundle = Bundle::first();
        $bundle->update(['image_url' => 'https://cdn.example.com/editor.jpg']);

        // The hub has no image: it omits image_url, and sends no is_published.
        $this->sync(['items' => $this->items('a'), 'checkout_product_id' => '1', 'short_description' => 'Hub 2'])->assertOk();
        $fresh = $bundle->fresh();
        $this->assertSame('https://cdn.example.com/editor.jpg', $fresh->image_url);
        $this->assertTrue($fresh->is_published);
        $this->assertSame('Hub 2', $fresh->short_description);

        // (a) A different hub image does not overwrite the stored editor image; other fields still win.
        $this->sync(['image_url' => 'https://hub.example.com/h.jpg', 'short_description' => 'Hub 3'])->assertOk();
        $this->assertSame('https://cdn.example.com/editor.jpg', $bundle->fresh()->image_url);
        $this->assertSame('Hub 3', $bundle->fresh()->short_description);

        // (b) A bundle with no stored image takes the hub image.
        $bundle->update(['image_url' => null]);
        $this->sync(['image_url' => 'https://hub.example.com/h.jpg'])->assertOk();
        $this->assertSame('https://hub.example.com/h.jpg', $bundle->fresh()->image_url);

        // (c) A new bundle takes the hub image.
        $this->sync(['hub_id' => 2, 'slug' => 'beta', 'image_url' => 'https://hub.example.com/n.jpg'])->assertOk();
        $this->assertSame('https://hub.example.com/n.jpg', Bundle::where('hub_id', 2)->first()->image_url);
    }

    public function test_bundle_edit_page_has_no_release_action_or_locked_text(): void
    {
        $this->sync()->assertOk();
        $bundle = Bundle::first();
        $bundle->update(['locked_fields' => ['name']]);
        $this->admin();
        Livewire::test(EditBundle::class, ['record' => $bundle->getKey()])
            ->assertActionDoesNotExist('release')->assertDontSee('Release to ea-hub')->assertDontSee('Locked fields', false);
    }

    public function test_ac13_save_guard_on_published(): void
    {
        $a = $this->product('a');
        $this->sync(['checkout_product_id' => '1261', 'items' => $this->items('a')]);
        $id = Bundle::first()->getKey();
        $this->admin();
        Livewire::test(EditBundle::class, ['record' => $id])->fillForm(['checkout_product_id' => ''])->call('save')
            ->assertHasFormErrors(['checkout_product_id' => 'required']);
        Livewire::test(EditBundle::class, ['record' => $id])->fillForm(['item_rows' => []])->call('save')
            ->assertHasFormErrors(['item_rows' => 'required']);
        $this->assertSame(BundleResource::MSG_NO_ID, 'Add a bestforextool product ID before publishing.');
        $this->assertSame('1261', Bundle::first()->checkout_product_id);
        $this->assertSame([$a->id], Bundle::first()->products->pluck('id')->all());
    }

    public function test_ac14_badges(): void
    {
        $this->product('off', ['is_active' => false]);
        $this->product('on');
        $this->sync(['hub_id' => 1, 'name' => 'NoId', 'slug' => 'noid', 'items' => $this->items('on')]);
        $this->sync(['hub_id' => 2, 'name' => 'NoEas', 'slug' => 'noeas', 'checkout_product_id' => '1']);
        $this->sync(['hub_id' => 3, 'name' => 'Hidden', 'slug' => 'hidden', 'checkout_product_id' => '1', 'items' => $this->items('off')]);
        $this->sync(['hub_id' => 4, 'name' => 'Fine', 'slug' => 'fine', 'checkout_product_id' => '1', 'items' => $this->items('on')]);
        $this->admin();
        $badges = fn ($name) => BundleResource::badges(Bundle::where('name', $name)
            ->withCount(['products', 'products as active_products_count' => fn ($q) => $q->where('is_active', true)])->first());
        $this->assertSame(['No product ID'], $badges('NoId'));
        $this->assertSame(['No EAs'], $badges('NoEas'));
        $this->assertSame(['All EAs hidden'], $badges('Hidden'));
        $this->assertSame([], $badges('Fine'));
        Livewire::test(ListBundles::class)->assertSee('No product ID')->assertSee('No EAs')->assertSee('All EAs hidden');
    }

    public function test_ac9_test_checkout_link_default_plan(): void
    {
        $this->sync(['type' => 'membership', 'name' => 'M', 'slug' => 'm', 'checkout_product_id' => '1261', 'checkout_variation_id' => '2001',
            'plans' => [['label' => 'a', 'variation_id' => '3001'], ['label' => 'b', 'variation_id' => '3002']]]);
        $this->sync(['hub_id' => 2, 'name' => 'NoId', 'slug' => 'noid']);
        $this->admin();
        $expected = app(CheckoutUrlBuilder::class)->build('1261', '3001', 'm', 'membership_page');
        Livewire::test(EditBundle::class, ['record' => Bundle::where('slug', 'm')->first()->getKey()])
            ->assertActionVisible('test_checkout')->assertActionHasUrl('test_checkout', $expected)->assertActionShouldOpenUrlInNewTab('test_checkout');
        Livewire::test(EditBundle::class, ['record' => Bundle::where('slug', 'noid')->first()->getKey()])->assertActionHidden('test_checkout');
    }

    public function test_ac15_ac16_ac17_public_api(): void
    {
        $md = "## Verdict\n\n**Solid** EA with <b>html</b> and a very long text ".str_repeat('word ', 60);
        $this->product('a', ['sale_price_cents' => 9900, 'price_cents' => 12900, 'thumbnail_url' => '/storage/a.png', 'short_description' => 'Short A']);
        $this->product('b', ['is_active' => false]);
        $this->product('c', ['price_cents' => 0, 'sale_price_cents' => 0]);
        SetReview::create(['slug' => 'a-set', 'product_slug' => 'a', 'is_published' => true, 'content' => ['final_verdict' => $md]]);
        $this->sync(['type' => 'membership', 'name' => 'M', 'slug' => 'm', 'checkout_product_id' => '1261', 'checkout_variation_id' => '555',
            'items' => $this->items('a', 'b', 'c'),
            'plans' => [['label' => '1 month', 'variation_id' => '2001', 'price_cents' => 1900], ['label' => '1 year', 'variation_id' => '2002', 'price_cents' => null]]])->assertOk();
        $this->sync(['hub_id' => 2, 'name' => 'B', 'slug' => 'bun', 'checkout_product_id' => '1261', 'items' => $this->items('c')]);

        $r = $this->getJson('/api/memberships/m')->assertOk();
        $d = $r->json('data');
        $this->assertSame(['a', 'c'], array_column(array_column($d['items'], 'product'), 'slug'));
        $this->assertSame(2, $d['item_count']);
        $pa = $d['items'][0]['product'];
        $this->assertSame('Short A', $pa['short_description']);
        $this->assertEquals(99, $pa['price']);
        $this->assertStringStartsWith('http', $pa['thumbnail_url']);
        $this->assertLessThanOrEqual(161, mb_strlen($pa['verdict']));
        $this->assertDoesNotMatchRegularExpression('/[#*<]/', $pa['verdict']);
        $pc = $d['items'][1]['product'];
        $this->assertNull($pc['verdict']);
        $this->assertNull($pc['price']);
        $this->assertNull($pc['thumbnail_url']);
        $this->assertCount(2, $d['plans']);
        $this->assertStringContainsString('add-to-cart=1261', $d['plans'][0]['buy_url']);
        $this->assertStringContainsString('variation_id=2001', $d['plans'][0]['buy_url']);
        $this->assertStringContainsString('variation_id=2002', $d['plans'][1]['buy_url']);
        $this->assertEquals([19, null], array_column($d['plans'], 'price'));
        $this->assertSame($d['plans'][0]['buy_url'], $d['buy_url']);
        $this->assertSame($d['buy_url'], $this->getJson('/api/memberships')->json('data.0.buy_url'));
        foreach (['checkout_product_id', 'checkout_variation_id', '"variation_id"', 'skipped_items', 'locked_fields'] as $k) {
            $this->assertStringNotContainsString($k, $r->getContent());
        }
        $this->getJson('/api/bundles/bun')->assertOk()->assertJsonPath('data.plans', []);

        config(['checkout.enabled' => false]);
        $d = $this->getJson('/api/memberships/m')->json('data');
        $this->assertNull($d['buy_url']);
        $this->assertSame([null, null], array_column($d['plans'], 'buy_url'));
    }

    public function test_ac17_plans_on_bundle_422_and_clear(): void
    {
        $this->sync(['plans' => [['label' => 'x', 'variation_id' => '1']]])->assertStatus(422)->assertJsonValidationErrors('plans');
        $this->sync(['type' => 'membership', 'plans' => [['label' => 'x', 'variation_id' => '1'], ['label' => 'x', 'variation_id' => '2']]])->assertStatus(422);
        $this->sync(['type' => 'membership', 'plans' => [['label' => 'x', 'variation_id' => '1']]])->assertOk();
        $this->sync(['type' => 'membership'])->assertOk();
        $this->assertCount(1, Bundle::first()->plans);
        $this->sync(['type' => 'membership', 'plans' => null])->assertOk();
        $this->assertNull(Bundle::first()->plans);
    }
}
