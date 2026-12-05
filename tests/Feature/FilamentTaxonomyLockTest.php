<?php

namespace Tests\Feature;

use App\Filament\Resources\CurrencyPairResource;
use App\Filament\Resources\CurrencyPairResource\Pages\CreateCurrencyPair;
use App\Filament\Resources\EaCategoryResource;
use App\Filament\Resources\EaCategoryResource\Pages\EditEaCategory;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentTaxonomyLockTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function login(bool $admin = true): void
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => $admin])->save();
        $this->actingAs($u);
    }

    private function product(array $o = []): Product
    {
        // FileUpload only hydrates files that exist on its disk.
        Storage::fake('ea_images');
        Storage::disk('ea_images')->put('qa-ea/t.png', 'x');
        Storage::disk('ea_images')->put('qa-ea/gallery/a.png', 'x');

        return Product::create($o + [
            'slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'status' => 'draft',
            'short_description' => 'Old short', 'thumbnail_url' => '/images/eas/qa-ea/t.png',
            'extended' => ['short_description' => 'Old short', 'description_md' => 'Old md',
                'images' => [['url' => '/images/eas/qa-ea/gallery/a.png', 'alt_text' => 'A', 'caption' => 'A', 'section' => 'overview']]],
        ]);
    }

    private function cat(string $slug): int
    {
        return EaCategory::where('slug', $slug)->value('id');
    }

    private function page(Product $p)
    {
        return Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);
    }

    public function test_save_without_changes_adds_no_lock_and_keeps_taxonomy(): void
    {
        $this->login();
        $p = $this->product();
        $p->eaCategories()->sync([$this->cat('forex-ea-mt5')]);
        $p->currencyPairs()->sync([CurrencyPair::where('slug', 'xauusd')->value('id')]);

        $this->page($p)->call('save')->assertHasNoFormErrors();

        $p->refresh();
        $this->assertNull($p->locked_fields);
        $this->assertSame(['forex-ea-mt5'], $p->eaCategories()->pluck('slug')->all());
        $this->assertSame(['xauusd'], $p->currencyPairs()->pluck('slug')->all());
        $this->assertSame('/images/eas/qa-ea/t.png', $p->thumbnail_url);
    }

    public function test_ac2_adding_mt4_and_changing_short_description_locks_both_and_shows_indicator(): void
    {
        $this->login();
        $p = $this->product();
        $p->eaCategories()->sync([$this->cat('forex-ea-mt5')]);
        $group = EaCategory::where('slug', 'forex-ea')->value('id');

        $this->page($p)
            ->set('data.ea_cat_groups.'.$group, [$this->cat('forex-ea-mt4'), $this->cat('forex-ea-mt5')])
            ->set('data.short_description', 'New short')
            ->call('save')->assertHasNoFormErrors()
            ->assertSee('data-testid="locked-indicator"', false);

        $p->refresh();
        $this->assertEqualsCanonicalizing(['ea_categories', 'short_description'], $p->locked_fields);
        $this->assertEqualsCanonicalizing(['forex-ea-mt4', 'forex-ea-mt5'], $p->eaCategories()->pluck('slug')->all());
        $this->assertSame('New short', $p->short_description);
    }

    public function test_saving_meta_through_the_edit_page_locks_meta_fields(): void
    {
        $this->login();
        $p = $this->product();

        $this->page($p)
            ->set('data.meta_title', 'Editor title')
            ->set('data.meta_description', 'Editor description')
            ->call('save')->assertHasNoFormErrors();

        $p->refresh();
        $this->assertEqualsCanonicalizing(['meta_title', 'meta_description'], $p->locked_fields);
        $this->assertSame('Editor title', $p->meta_title);
    }

    public function test_pairs_description_and_gallery_locks_use_exact_keys(): void
    {
        $this->login();
        $p = $this->product();

        $this->page($p)
            ->set('data.currency_pair_ids', [CurrencyPair::where('slug', 'eurusd')->value('id')])
            ->set('data.description_md', 'Changed md')
            ->set('data.gallery_images', [])
            ->call('save')->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(
            ['currency_pairs', 'extended.description_md', 'extended.images'],
            $p->refresh()->locked_fields
        );
        $this->assertSame(['eurusd'], $p->currencyPairs()->pluck('slug')->all());
    }

    public function test_unchecking_all_categories_is_a_real_change(): void
    {
        $this->login();
        $p = $this->product();
        $p->eaCategories()->sync([$this->cat('forex-ea-mt5')]);
        $group = EaCategory::where('slug', 'forex-ea')->value('id');

        $this->page($p)->set('data.ea_cat_groups.'.$group, [])->call('save');

        $this->assertSame(['ea_categories'], $p->refresh()->locked_fields);
        $this->assertSame(0, $p->eaCategories()->count());
    }

    public function test_set_review_data_is_saved_as_before_and_never_locked(): void
    {
        $this->login();
        $p = $this->product(['set_review_data' => ['final_verdict' => 'Verdict']]);

        $this->page($p)->set('data.sr_final_verdict', 'New verdict')->call('save');

        $p->refresh();
        $this->assertSame('New verdict', $p->set_review_data['final_verdict']);
        $this->assertNull($p->locked_fields);
    }

    public function test_ac4_release_then_sync_overwrites(): void
    {
        $this->login();
        $p = $this->product(['locked_fields' => ['short_description', 'ea_categories']]);
        $payload = ['slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'short_description' => 'From hub', 'ea_categories' => ['forex-ea-mt4']];

        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $payload)
            ->assertJsonPath('skipped_locked', ['short_description', 'ea_categories']);
        $this->assertSame('Old short', $p->refresh()->short_description);

        $this->page($p)->assertSee('Release to ea-hub')
            ->callAction('release', ['keys' => ['short_description']])
            ->assertHasNoActionErrors();
        $this->assertSame(['ea_categories'], $p->refresh()->locked_fields);

        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $payload)
            ->assertJsonPath('skipped_locked', ['ea_categories']);
        $this->assertSame('From hub', $p->refresh()->short_description);
    }

    public function test_release_action_hidden_when_nothing_locked(): void
    {
        $this->login();
        $this->page($this->product())->assertActionHidden('release');
    }

    public function test_ac11_rename_category_is_served_by_api_and_new_pair_is_listed(): void
    {
        $this->login();
        $c = EaCategory::where('slug', 'source-code')->first();

        Livewire::test(EditEaCategory::class, ['record' => $c->getRouteKey()])
            ->fillForm(['name' => 'Source Code Pack'])->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/ea-categories')->assertJsonFragment(['slug' => 'source-code', 'name' => 'Source Code Pack']);

        Livewire::test(CreateCurrencyPair::class)
            ->fillForm(['symbol' => 'USDJPY', 'slug' => 'usdjpy', 'sort_order' => 70, 'is_active' => true])
            ->call('create')->assertHasNoFormErrors();
        $this->getJson('/api/currency-pairs')->assertJsonFragment(['slug' => 'usdjpy']);
    }

    public function test_ac24_reserved_slug_and_path_show_a_clear_message(): void
    {
        $this->login();
        $c = EaCategory::where('slug', 'source-code')->first();

        Livewire::test(EditEaCategory::class, ['record' => $c->getRouteKey()])
            ->fillForm(['slug' => 'tools'])->call('save')->assertHasFormErrors(['slug'])
            ->fillForm(['slug' => 'source-code', 'path' => 'shop/sub'])->call('save')->assertHasFormErrors(['path']);
        $this->assertSame('source-code', $c->refresh()->slug);

        Livewire::test(CreateCurrencyPair::class)
            ->fillForm(['symbol' => 'X', 'slug' => 'tools', 'sort_order' => 1])
            ->call('create')->assertHasFormErrors(['slug']);
    }

    public function test_editor_cannot_change_slug_create_or_delete(): void
    {
        $this->login(admin: false);
        $c = EaCategory::where('slug', 'source-code')->first();

        Livewire::test(EditEaCategory::class, ['record' => $c->getRouteKey()])
            ->fillForm(['slug' => 'hacked', 'name' => 'Renamed'])->call('save');

        $c->refresh();
        $this->assertSame('source-code', $c->slug);
        $this->assertSame('Renamed', $c->name);
        $this->assertFalse(EaCategoryResource::canCreate());
        $this->assertFalse(CurrencyPairResource::canDelete($c));
    }

    public function test_bug4_hub_hosted_gallery_rows_survive_unrelated_save_and_do_not_lock_images(): void
    {
        $this->login();
        $hub = ['url' => '/images/eas/hub-only/x.png', 'alt_text' => 'H', 'caption' => 'H', 'section' => 'overview'];
        $p = $this->product();
        $p->update(['extended' => ['short_description' => 'Old short', 'description_md' => 'Old md', 'images' => [$hub]]]);
        $group = EaCategory::where('slug', 'forex-ea')->value('id');

        $this->page($p)
            ->set('data.ea_cat_groups.'.$group, [$this->cat('forex-ea-mt4')])
            ->set('data.short_description', 'New short')
            ->call('save')->assertHasNoFormErrors();

        $p->refresh();
        $this->assertSame(['ea_categories', 'short_description'], $p->locked_fields);
        $this->assertSame([$hub], $p->extended['images']);
        $p->update(['status' => 'published']);
        $this->getJson('/api/products/qa-ea')->assertOk()->assertJsonCount(1, 'data.extended.images');
    }

    public function test_bug4_real_gallery_edit_locks_images_and_keeps_hub_rows(): void
    {
        $this->login();
        $hub = ['url' => '/images/eas/hub-only/x.png', 'alt_text' => 'H', 'caption' => 'H', 'section' => 'overview'];
        $p = $this->product();
        $ext = $p->extended;
        $ext['images'][] = $hub;
        $p->update(['extended' => $ext]);

        $this->page($p)->set('data.gallery_images', [])->call('save')->assertHasNoFormErrors();

        $p->refresh();
        $this->assertSame(['extended.images'], $p->locked_fields);
        $this->assertSame([$hub], $p->extended['images']);
    }
}
