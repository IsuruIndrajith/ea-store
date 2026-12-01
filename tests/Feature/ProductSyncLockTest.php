<?php

namespace Tests\Feature;

use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSyncLockTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function payload(array $o = []): array
    {
        return $o + [
            'slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900,
        ];
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $this->payload($o));
    }

    private function existing(array $attrs = []): Product
    {
        return Product::create($attrs + [
            'slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'is_active' => true,
        ]);
    }

    private function cats(string $slug = 'qa-ea'): array
    {
        return Product::where('slug', $slug)->first()->eaCategories()->orderBy('slug')->pluck('slug')->all();
    }

    private function pairs(): array
    {
        return Product::where('slug', 'qa-ea')->first()->currencyPairs()->orderBy('slug')->pluck('slug')->all();
    }

    // ─── P1-AC15 backwards compatible ────────────────────────────────────────

    public function test_ac15_payload_without_taxonomy_keys_leaves_pivots_untouched(): void
    {
        $p = $this->existing();
        $p->eaCategories()->sync([EaCategory::where('slug', 'forex-ea-mt5')->value('id')]);
        $p->currencyPairs()->sync([CurrencyPair::where('slug', 'xauusd')->value('id')]);

        $this->sync()->assertSuccessful()->assertJsonPath('skipped_locked', [])->assertJsonPath('created_inactive', []);

        $this->assertSame(['forex-ea-mt5'], $this->cats());
        $this->assertSame(['xauusd'], $this->pairs());
    }

    public function test_ac15_payload_without_thumbnail_and_short_description_leaves_them_untouched(): void
    {
        $this->existing(['thumbnail_url' => '/storage/t.jpg', 'short_description' => 'Editor text']);

        $this->sync()->assertSuccessful();

        $this->assertDatabaseHas('products', ['slug' => 'qa-ea', 'thumbnail_url' => '/storage/t.jpg', 'short_description' => 'Editor text']);
    }

    public function test_present_thumbnail_and_short_description_are_written_when_unlocked_and_explicit_null_clears(): void
    {
        $this->existing(['thumbnail_url' => '/old.jpg', 'short_description' => 'old']);

        $this->sync(['thumbnail_url' => '/new.jpg', 'short_description' => 'new'])->assertSuccessful();
        $this->assertDatabaseHas('products', ['slug' => 'qa-ea', 'thumbnail_url' => '/new.jpg', 'short_description' => 'new']);

        $this->sync(['short_description' => null])->assertSuccessful();
        $this->assertNull(Product::first()->short_description);
    }

    public function test_create_returns_201_and_taxonomy_applied(): void
    {
        $this->sync(['ea_categories' => ['forex-ea-mt5'], 'currency_pairs' => ['xauusd']])
            ->assertCreated()
            ->assertJsonPath('data.ea_categories', ['forex-ea-mt5'])
            ->assertJsonPath('data.currency_pairs', ['xauusd']);
    }

    // ─── Rules 1-4 ───────────────────────────────────────────────────────────

    public function test_present_list_replaces_pivots_and_empty_list_clears(): void
    {
        $this->sync(['ea_categories' => ['forex-ea-mt5', 'source-code'], 'currency_pairs' => ['xauusd']])->assertSuccessful();
        $this->assertSame(['forex-ea-mt5', 'source-code'], $this->cats());

        $this->sync(['ea_categories' => ['forex-ea-mt4'], 'currency_pairs' => []])->assertSuccessful();
        $this->assertSame(['forex-ea-mt4'], $this->cats());
        $this->assertSame([], $this->pairs());
    }

    public function test_unknown_slug_creates_inactive_row_and_is_reported(): void
    {
        $r = $this->sync(['ea_categories' => ['brand-new'], 'currency_pairs' => ['usdjpy']])->assertSuccessful();

        $r->assertJsonPath('created_inactive.0.type', 'ea_category')
            ->assertJsonPath('created_inactive.0.slug', 'brand-new')
            ->assertJsonPath('created_inactive.0.name', 'Brand New')
            ->assertJsonPath('created_inactive.0.is_active', false)
            ->assertJsonPath('created_inactive.1.symbol', 'USDJPY')
            ->assertJsonPath('data.ea_categories', []);
        $this->assertDatabaseHas('ea_categories', ['slug' => 'brand-new', 'path' => 'brand-new', 'is_active' => false, 'parent_id' => null]);
        $this->assertDatabaseHas('currency_pairs', ['slug' => 'usdjpy', 'is_active' => false]);
        $this->assertSame(['brand-new'], $this->cats());

        $this->sync(['ea_categories' => ['brand-new']])->assertJsonPath('created_inactive', []);
    }

    public function test_group_slug_is_422_and_nothing_is_written(): void
    {
        $this->sync(['name' => 'Should not save', 'ea_categories' => ['forex-ea']])
            ->assertStatus(422)->assertJsonValidationErrors(['ea_categories.0']);

        $this->assertSame(0, Product::count());
    }

    public function test_reserved_unknown_slug_is_422(): void
    {
        $this->sync(['ea_categories' => ['tools']])->assertStatus(422)->assertJsonValidationErrors(['ea_categories.0']);
        $this->assertSame(0, Product::count());
    }

    public function test_requires_internal_token(): void
    {
        $this->postJson('/api/internal/products/sync', $this->payload())->assertUnauthorized();
        $this->postJson('/api/internal/products/qa-ea/taxonomy', [])->assertUnauthorized();
    }

    // ─── P1-AC2 / AC3 / AC4 locks ────────────────────────────────────────────

    public function test_ac2_locked_taxonomy_and_text_are_kept_and_reported(): void
    {
        $p = $this->existing([
            'short_description' => 'QA EDITOR TEXT', 'thumbnail_url' => '/editor.jpg',
            'locked_fields' => ['ea_categories', 'currency_pairs', 'short_description', 'thumbnail_url'],
        ]);
        $p->eaCategories()->sync(EaCategory::whereIn('slug', ['forex-ea-mt4', 'forex-ea-mt5'])->pluck('id'));
        $p->currencyPairs()->sync([CurrencyPair::where('slug', 'xauusd')->value('id')]);

        $r = $this->sync([
            'ea_categories' => [], 'currency_pairs' => [], 'short_description' => 'hub', 'thumbnail_url' => '/hub.jpg',
        ])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['ea_categories', 'currency_pairs', 'short_description', 'thumbnail_url'], $r->json('skipped_locked'));
        $this->assertSame(['forex-ea-mt4', 'forex-ea-mt5'], $this->cats());
        $this->assertSame(['xauusd'], $this->pairs());
        $this->assertDatabaseHas('products', ['slug' => 'qa-ea', 'short_description' => 'QA EDITOR TEXT', 'thumbnail_url' => '/editor.jpg']);
        $r->assertJsonPath('data.short_description', 'QA EDITOR TEXT');
    }

    public function test_ac2_locked_extended_subkeys_kept_rest_replaced(): void
    {
        $this->existing([
            'extended' => ['description_md' => 'EDITOR MD', 'images' => [['url' => '/e.jpg']], 'short_description' => 'ed intro', 'other' => 'old'],
            'locked_fields' => ['extended.description_md', 'extended.images'],
        ]);

        $r = $this->sync(['extended' => ['description_md' => 'HUB MD', 'images' => [['url' => '/h.jpg']], 'short_description' => 'hub intro', 'other' => 'new']])
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['extended.description_md', 'extended.images'], $r->json('skipped_locked'));
        $ext = Product::first()->extended;
        $this->assertSame('EDITOR MD', $ext['description_md']);
        $this->assertSame([['url' => '/e.jpg']], $ext['images']);
        $this->assertSame('hub intro', $ext['short_description']);
        $this->assertSame('new', $ext['other']);
    }

    public function test_locked_short_description_also_keeps_extended_short_description(): void
    {
        $this->existing(['extended' => ['short_description' => 'ed'], 'locked_fields' => ['short_description']]);

        $this->sync(['extended' => ['short_description' => 'hub', 'description_md' => 'x']])->assertSuccessful();

        $this->assertEquals(['short_description' => 'ed', 'description_md' => 'x'], Product::first()->extended);
    }

    public function test_locked_extended_key_is_not_nulled_when_payload_has_no_extended(): void
    {
        $this->existing(['extended' => ['description_md' => 'EDITOR', 'old' => 1], 'locked_fields' => ['extended.description_md']]);

        $this->sync()->assertSuccessful()->assertJsonPath('skipped_locked', []);

        $this->assertSame(['description_md' => 'EDITOR'], Product::first()->extended);
    }

    public function test_ac3_unlocked_taxonomy_is_overwritten_by_hub(): void
    {
        $p = $this->existing();
        $p->eaCategories()->sync([EaCategory::where('slug', 'forex-ea-mt5')->value('id')]);

        $this->sync(['ea_categories' => []])->assertSuccessful();

        $this->assertSame([], $this->cats());
    }

    public function test_ac4_released_key_is_overwritten_on_next_sync(): void
    {
        $p = $this->existing(['locked_fields' => ['ea_categories', 'short_description']]);
        $p->eaCategories()->sync([EaCategory::where('slug', 'forex-ea-mt5')->value('id')]);
        $this->sync(['ea_categories' => ['source-code'], 'short_description' => 'hub'])->assertSuccessful();
        $this->assertSame(['forex-ea-mt5'], $this->cats());

        $p->update(['locked_fields' => []]);
        $this->sync(['ea_categories' => ['source-code'], 'short_description' => 'hub'])->assertSuccessful()->assertJsonPath('skipped_locked', []);

        $this->assertSame(['source-code'], $this->cats());
        $this->assertSame('hub', Product::first()->short_description);
    }

    public function test_sync_never_modifies_locked_fields_and_hub_owned_fields_are_never_locked(): void
    {
        $this->existing(['locked_fields' => ['ea_categories'], 'name' => 'Old name']);

        $this->sync(['name' => 'Hub name', 'is_active' => false])->assertSuccessful();

        $this->assertSame(['ea_categories'], Product::first()->locked_fields);
        $this->assertDatabaseHas('products', ['slug' => 'qa-ea', 'name' => 'Hub name', 'is_active' => false]);
    }

    // ─── P1-AC16 idempotent ──────────────────────────────────────────────────

    public function test_ac16_same_payload_twice_gives_identical_state(): void
    {
        $payload = ['ea_categories' => ['forex-ea-mt5', 'new-one'], 'currency_pairs' => ['xauusd'], 'short_description' => 's',
            'extended' => ['description_md' => 'd'], 'categories' => ['forex-ea']];
        $this->existing(['locked_fields' => ['thumbnail_url']]);

        $this->sync($payload)->assertSuccessful();
        $snap = fn () => [
            Product::first()->makeHidden(['updated_at'])->toArray(),
            Product::first()->eaCategories()->pluck('ea_categories.id')->sort()->values()->all(),
            Product::first()->currencyPairs()->pluck('currency_pairs.id')->sort()->values()->all(),
            EaCategory::count(),
        ];
        $first = $snap();

        $this->sync($payload)->assertSuccessful()->assertJsonPath('created_inactive', []);

        $this->assertSame($first, $snap());
    }

    // ─── taxonomy endpoint ───────────────────────────────────────────────────

    private function taxonomy(string $slug, array $body)
    {
        return $this->withToken(self::KEY)->postJson("/api/internal/products/$slug/taxonomy", $body);
    }

    public function test_taxonomy_endpoint_replaces_and_leaves_absent_keys(): void
    {
        $p = $this->existing();
        $p->currencyPairs()->sync([CurrencyPair::where('slug', 'eurusd')->value('id')]);

        $this->taxonomy('qa-ea', ['ea_categories' => ['forex-ea-mt5']])->assertOk()
            ->assertJsonPath('data.slug', 'qa-ea')
            ->assertJsonPath('data.ea_categories', ['forex-ea-mt5'])
            ->assertJsonPath('data.currency_pairs', ['eurusd'])
            ->assertJsonPath('skipped_locked', [])->assertJsonPath('created_inactive', []);
    }

    public function test_taxonomy_endpoint_respects_locks_unknown_group_and_404(): void
    {
        $this->existing(['locked_fields' => ['ea_categories']]);

        $this->taxonomy('qa-ea', ['ea_categories' => ['source-code'], 'currency_pairs' => ['zzzusd']])->assertOk()
            ->assertJsonPath('skipped_locked', ['ea_categories'])
            ->assertJsonPath('created_inactive.0.slug', 'zzzusd');
        $this->assertSame([], $this->cats());

        $this->taxonomy('qa-ea', ['currency_pairs' => ['xauusd'], 'ea_categories' => ['forex-ea']])->assertStatus(422);

        $this->taxonomy('missing-ea', ['ea_categories' => []])->assertNotFound()->assertJsonPath('message', 'Product not found.');
    }

    public function test_taxonomy_endpoint_rejects_malformed_input(): void
    {
        $this->existing();
        $this->taxonomy('qa-ea', ['ea_categories' => 'forex-ea-mt5'])->assertStatus(422);
        $this->taxonomy('qa-ea', ['currency_pairs' => ['Bad Slug!']])->assertStatus(422);
    }

    public function test_bug1_sync_rejects_101_slugs_and_writes_nothing_but_accepts_100(): void
    {
        $slugs = fn (int $n) => array_map(fn ($i) => "bulk-$i", range(1, $n));

        $this->sync(['ea_categories' => $slugs(101)])->assertStatus(422)->assertJsonValidationErrors('ea_categories');
        $this->sync(['currency_pairs' => $slugs(101)])->assertStatus(422)->assertJsonValidationErrors('currency_pairs');
        $this->assertSame(0, Product::count());
        $this->assertSame(0, EaCategory::where('slug', 'like', 'bulk-%')->count());

        $this->sync(['ea_categories' => $slugs(100)])->assertSuccessful();
    }
}
