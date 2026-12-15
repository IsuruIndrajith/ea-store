<?php

namespace Tests\Feature;

use App\Filament\Resources\BundleResource;
use App\Filament\Resources\BundleResource\Pages\EditBundle;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Bundle;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

/** DW-1..DW-3. Data: products created in each test with Product::create / DB::table (seeded, not production data). */
class DraftWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'dw-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function user(bool $admin): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => $admin])->save();

        return $u;
    }

    private function product(array $o = []): Product
    {
        return Product::create($o + [
            'slug' => 'dw-ea', 'name' => 'DW EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'status' => 'draft',
            'meta_title' => 'SEO title', 'meta_description' => 'Meta desc',
        ]);
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $o + [
            'external_id' => 'ea-hub:ea:1', 'slug' => 'dw-ea', 'name' => 'DW EA', 'version' => 'v1', 'platform' => 'MT5',
            'market' => 'XAUUSD', 'price_cents' => 4900, 'sale_price_cents' => 4900,
            'meta_title' => 'Hub title', 'meta_description' => 'Hub desc',
        ]);
    }

    // ─── AC7 migration ───────────────────────────────────────────────────────

    public function test_ac7_migration_backfills_status_from_is_active_and_keeps_slug_and_published_at(): void
    {
        $path = 'database/migrations/2026_12_05_100000_add_status_and_external_id_to_products.php';
        Artisan::call('migrate:rollback', ['--path' => $path]);
        $this->assertFalse(\Schema::hasColumn('products', 'status'));
        $base = ['name' => 'N', 'version' => 'v', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1];
        $at = '2026-01-02 03:04:05';
        DB::table('products')->insert([
            $base + ['slug' => 'live', 'is_active' => 1, 'published_at' => $at],
            $base + ['slug' => 'off', 'is_active' => 0, 'published_at' => null],
        ]);

        Artisan::call('migrate', ['--path' => $path]);

        $live = DB::table('products')->where('slug', 'live')->first();
        $off = DB::table('products')->where('slug', 'off')->first();
        $this->assertSame(['published', 1, $at], [$live->status, (int) $live->is_active, $live->published_at]);
        $this->assertSame(['draft', 0, null], [$off->status, (int) $off->is_active, $off->published_at]);
        $this->assertNull($live->external_id);
    }

    // ─── AC8 derived is_active, public visibility ────────────────────────────

    public function test_ac8_is_active_follows_status_and_only_published_is_public(): void
    {
        $p = $this->product();
        $this->assertFalse($p->fresh()->is_active);
        $this->getJson('/api/products/dw-ea')->assertNotFound();

        $p->update(['status' => 'published']);
        $this->assertTrue($p->fresh()->is_active);
        $this->getJson('/api/products/dw-ea')->assertOk();

        $p->update(['status' => 'in_review']);
        $this->assertFalse($p->fresh()->is_active);
        $this->getJson('/api/products/dw-ea')->assertNotFound();
    }

    public function test_ac8_draft_is_visible_with_preview_token(): void
    {
        config(['services.ea_store.preview_secret' => 'tok']);
        $this->product();
        $this->getJson('/api/products/dw-ea?preview_token=tok')->assertOk();
    }

    // ─── AC9 matching ────────────────────────────────────────────────────────

    public function test_ac9_new_product_is_created_as_draft_with_external_id_and_seo(): void
    {
        $this->sync()->assertSuccessful();
        $this->assertDatabaseHas('products', [
            'slug' => 'dw-ea', 'external_id' => 'ea-hub:ea:1', 'status' => 'draft', 'is_active' => false,
            'meta_title' => 'Hub title', 'meta_description' => 'Hub desc',
        ]);
    }

    public function test_ac9_matches_by_external_id_even_when_payload_slug_differs(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:1', 'slug' => 'editor-slug']);

        $r = $this->sync(['slug' => 'hub-renamed', 'name' => 'Renamed'])->assertSuccessful();

        $this->assertSame(1, Product::count());
        $this->assertDatabaseHas('products', ['slug' => 'editor-slug', 'name' => 'Renamed']);
        $this->assertContains('slug', $r->json('skipped_locked'));
    }

    public function test_ac9_unowned_slug_is_claimed(): void
    {
        $this->product(['external_id' => null]);
        $this->sync(['name' => 'Claimed'])->assertSuccessful();
        $this->assertSame(1, Product::count());
        $this->assertDatabaseHas('products', ['slug' => 'dw-ea', 'external_id' => 'ea-hub:ea:1', 'name' => 'Claimed']);
    }

    public function test_ac9_slug_owned_by_another_external_id_returns_422(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:99']);
        $this->sync()->assertStatus(422)->assertJsonPath('suggested_slug', 'dw-ea-2')->assertJsonPath('errors.slug.0', 'Slug already used by another product.');
        $this->assertSame(1, Product::count());
        $this->assertDatabaseHas('products', ['external_id' => 'ea-hub:ea:99', 'name' => 'DW EA']);
    }

    public function test_external_id_is_unique_in_the_database(): void
    {
        $this->product(['external_id' => 'x']);
        $this->expectException(QueryException::class);
        $this->product(['slug' => 'other', 'external_id' => 'x']);
    }

    // ─── AC10 ignored publish fields ─────────────────────────────────────────

    public function test_ac10_status_is_active_and_published_at_in_payload_are_ignored_and_logged(): void
    {
        Log::shouldReceive('warning')->once()->with('product sync: ignored publish fields', \Mockery::on(
            fn ($c) => $c['external_id'] === 'ea-hub:ea:1' && $c['keys'] === ['status', 'is_active', 'published_at']
        ));
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $r = $this->sync(['status' => 'published', 'is_active' => true, 'published_at' => '2020-01-01'])->assertSuccessful();

        $r->assertJsonPath('ignored_fields', ['status', 'is_active', 'published_at']);
        $this->assertDatabaseHas('products', ['slug' => 'dw-ea', 'status' => 'draft', 'is_active' => false, 'published_at' => null]);
        $this->getJson('/api/products/dw-ea')->assertNotFound();
    }

    // ─── AC11 re-import ──────────────────────────────────────────────────────

    public function test_ac11_draft_reimport_takes_hub_values_even_when_locked_fields_is_set(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:1', 'locked_fields' => ['meta_title']]);

        $r = $this->sync(['name' => 'New name', 'meta_title' => 'Hub title'])->assertSuccessful();

        $this->assertDatabaseHas('products', ['name' => 'New name', 'meta_title' => 'Hub title', 'meta_description' => 'Hub desc', 'status' => 'draft']);
        $this->assertNotContains('meta_title', $r->json('skipped_locked'));
    }

    /** @dataProvider frozenStatuses */
    public function test_gate1_reimport_into_published_leaves_the_live_row_and_creates_a_pending_draft(string $status): void
    {
        $p = $this->product(['external_id' => 'ea-hub:ea:1', 'status' => $status]);
        $before = $p->fresh()->toArray();

        $r = $this->sync(['name' => 'Hub changed', 'meta_description' => 'Hub changed', 'price_cents' => 1, 'status' => 'published'])->assertOk();

        $this->assertSame($before, $p->fresh()->toArray());
        $r->assertJsonPath('pending_draft', true)->assertJsonPath('ignored_fields.0', 'status');
        $this->assertSame('Hub changed', ContentDraft::pendingFor($p)->data['meta_description']);
    }

    public static function frozenStatuses(): array
    {
        return [['published']];
    }

    public function test_reimport_into_in_review_is_treated_as_draft_and_written_directly(): void
    {
        $p = $this->product(['external_id' => 'ea-hub:ea:1', 'status' => 'in_review']);
        $this->sync(['meta_description' => 'Hub changed'])->assertSuccessful()->assertJsonMissingPath('pending_draft');
        $this->assertSame('Hub changed', $p->fresh()->meta_description);
        $this->assertNull(ContentDraft::pendingFor($p));
    }

    public function test_frozen_product_still_gets_its_external_id_on_first_claim(): void
    {
        $this->product(['status' => 'published', 'external_id' => null]);
        $this->sync(['name' => 'Hub changed'])->assertSuccessful();
        $this->assertDatabaseHas('products', ['slug' => 'dw-ea', 'external_id' => 'ea-hub:ea:1', 'name' => 'DW EA', 'status' => 'published']);
    }

    // ─── AC13-15 transitions ─────────────────────────────────────────────────

    public function test_ac14_admin_walks_draft_to_published_to_draft(): void
    {
        $admin = $this->user(true);
        $p = $this->product(['sku' => 'T10EA-0001']);

        $p->transitionTo('published', $admin);
        $this->assertTrue($p->fresh()->is_active);
        $this->assertNotNull($p->fresh()->published_at);
        $p->transitionTo('draft', $admin);
        $this->assertFalse($p->fresh()->is_active);
        $this->assertNotNull($p->fresh()->published_at);
    }

    public function test_ac14_publish_gate_blocks_incomplete_drafts_and_no_other_jump_exists(): void
    {
        $admin = $this->user(true);
        $p = $this->product(['meta_title' => '', 'meta_description' => '']);
        try {
            $p->transitionTo('published', $admin);
            $this->fail('the gate must refuse an incomplete product');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('SEO title', $e->getMessage());
            $this->assertStringContainsString('Meta description', $e->getMessage());
        }
        $this->assertSame('draft', $p->fresh()->status);

        try {
            $p->transitionTo('in_review', $admin);
            $this->fail('in_review is no longer a target');
        } catch (\DomainException) {
        }
        $this->assertSame('draft', $p->fresh()->status);
        $this->expectException(\DomainException::class);
        $p->fresh()->transitionTo('bogus', $admin);
    }

    public function test_ac14_non_admin_is_refused_server_side(): void
    {
        $p = $this->product();
        $this->expectException(AuthorizationException::class);
        try {
            $p->transitionTo('in_review', $this->user(false));
        } finally {
            $this->assertSame('draft', $p->fresh()->status);
        }
    }

    public function test_ac14_non_admin_cannot_open_the_edit_page(): void
    {
        $this->actingAs($this->user(false));
        $p = $this->product();
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertForbidden();
    }

    public function test_ac15_publish_gate_lists_only_missing_fields_and_keeps_status(): void
    {
        $admin = $this->user(true);
        $p = $this->product(['status' => 'in_review', 'meta_title' => null, 'meta_description' => '   ', 'sku' => null]);
        try {
            $p->transitionTo('published', $admin);
            $this->fail('should be blocked');
        } catch (\DomainException $e) {
            $this->assertSame('Cannot publish. Missing: SEO title, Meta description, EA ID (SKU).', $e->getMessage());
        }
        $this->assertSame('in_review', $p->fresh()->status);

        $p->update(['meta_title' => 'T']);
        $this->expectExceptionMessage('Cannot publish. Missing: Meta description, EA ID (SKU).');
        $p->fresh()->transitionTo('published', $admin);
    }

    public function test_ac15_publish_action_shows_the_notification_and_keeps_status(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['status' => 'in_review', 'meta_description' => null, 'sku' => 'T10EA-0001']);

        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->callAction('publish')
            ->assertNotified('Cannot publish. Missing: Meta description.');

        $this->assertSame('in_review', $p->fresh()->status);
    }

    public function test_ac14_filament_actions_follow_status_and_publish_works(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['sku' => 'T10EA-0001']);
        $page = fn () => Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);

        $page()->assertActionVisible('publish')->assertActionHidden('unpublish');
        $page()->callAction('publish');
        $this->assertSame('published', $p->fresh()->status);
        $this->getJson('/api/products/dw-ea')->assertOk();
        $page()->assertActionVisible('unpublish')->assertActionHidden('publish')->callAction('unpublish');
        $this->assertSame('draft', $p->fresh()->status);
    }

    // ─── AC16 slug ───────────────────────────────────────────────────────────

    public function test_ac16_slug_editable_before_first_publish_and_sets_no_lock(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product();
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->fillForm(['slug' => 'new-slug'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('new-slug', $p->fresh()->slug);
        $this->assertNull($p->fresh()->locked_fields);
    }

    public function test_ac16_slug_is_validated(): void
    {
        $this->actingAs($this->user(true));
        $this->product(['slug' => 'taken']);
        $p = $this->product(['slug' => 'mine']);
        $t = fn () => Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);
        $t()->fillForm(['slug' => 'Bad Slug'])->call('save')->assertHasFormErrors(['slug']);
        $t()->fillForm(['slug' => 'taken'])->call('save')->assertHasFormErrors(['slug']);
        $t()->fillForm(['slug' => ''])->call('save')->assertHasFormErrors(['slug' => 'required']);
    }

    public function test_ac16_slug_stays_editable_after_publish_with_a_redirect_warning(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['status' => 'published']);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->assertFormFieldIsEnabled('slug')
            ->fillForm(['slug' => 'dw-ea-new'])
            ->assertSee('creates a 301 redirect')
            ->assertSee('/product/dw-ea-new');
    }

    // ─── AC17-18 counters, list ──────────────────────────────────────────────

    public function test_ac17_counters_show_and_over_limit_is_still_saved(): void
    {
        $this->actingAs($this->user(true));
        $long = str_repeat('a', 200);
        $p = $this->product(['meta_title' => 'abc']);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->assertSee('3 / 60')
            ->assertSee('/ 160')
            ->fillForm(['meta_title' => str_repeat('t', 70), 'meta_description' => $long])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(200, mb_strlen($p->fresh()->meta_description));
    }

    public function test_ac18_list_has_status_column_and_filter(): void
    {
        $this->actingAs($this->user(true));
        $d = $this->product();
        $pub = $this->product(['slug' => 'pub', 'status' => 'published']);
        Livewire::test(ListProducts::class)
            ->assertTableColumnExists('status')
            ->assertTableColumnDoesNotExist('is_active')
            ->filterTable('status', 'published')
            ->assertCanSeeTableRecords([$pub])->assertCanNotSeeTableRecords([$d]);
    }

    // --- Fix cycle 1 ---------------------------------------------------------

    private function tax(string $slug, array $o = [])
    {
        return $this->withToken(self::KEY)->postJson("/api/internal/products/$slug/taxonomy", $o + ['ea_categories' => ['forex-ea-mt5']]);
    }

    public function test_m1_taxonomy_endpoint_changes_a_draft_but_not_in_review_or_published(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:1']);
        $this->tax('dw-ea', ['external_id' => 'ea-hub:ea:1'])->assertOk()->assertJsonMissingPath('frozen');
        $this->assertSame(['forex-ea-mt5'], Product::first()->eaCategories()->pluck('slug')->all());

        foreach (['in_review', 'published'] as $status) {
            $p = Product::first();
            $p->update(['status' => $status]);
            $p->eaCategories()->sync([]);
            $this->tax('dw-ea', ['external_id' => 'ea-hub:ea:1'])->assertOk()->assertJsonPath('frozen', true);
            $this->assertSame(0, $p->eaCategories()->count());
        }
    }

    public function test_m1_taxonomy_endpoint_resolves_by_external_id_and_slug_only_when_unowned(): void
    {
        $this->product(['slug' => 'renamed', 'external_id' => 'ea-hub:ea:1']);
        $this->product(['slug' => 'dw-ea', 'external_id' => 'ea-hub:ea:2']);
        $this->tax('dw-ea', ['external_id' => 'ea-hub:ea:1'])->assertOk()->assertJsonPath('data.slug', 'renamed');
        $this->tax('dw-ea')->assertNotFound(); // owned by ea:2, no identity sent
        Product::where('slug', 'dw-ea')->update(['external_id' => null]);
        $this->tax('dw-ea')->assertOk()->assertJsonPath('data.slug', 'dw-ea');
    }

    public function test_m1_taxonomy_endpoint_unknown_external_id_does_not_fall_back_to_an_owned_slug(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:2']);
        $this->tax('dw-ea', ['external_id' => 'ea-hub:ea:9'])->assertNotFound();
    }

    public function test_m2_bundle_token_cannot_publish_and_does_not_unpublish(): void
    {
        $bundle = fn (array $o = []) => $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', $o + [
            'hub_id' => 5, 'type' => 'bundle', 'name' => 'B', 'slug' => 'b',
        ])->assertSuccessful();

        $bundle(['is_published' => true, 'status' => 'published']);
        $this->assertFalse(Bundle::first()->is_published);
        Bundle::first()->update(['is_published' => true]);
        $bundle(['is_published' => false]);
        $this->assertTrue(Bundle::first()->is_published);
        $bundle(['name' => 'B2']);
        $this->assertTrue(Bundle::first()->is_published);
    }

    public function test_m2_bundle_sync_logs_ignored_fields(): void
    {
        Log::shouldReceive('warning')->once()->with('bundle sync: ignored publish fields', \Mockery::on(fn ($c) => $c['keys'] === ['is_published']));
        $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', [
            'hub_id' => 5, 'type' => 'bundle', 'name' => 'B', 'slug' => 'b', 'is_published' => true,
        ])->assertSuccessful();
    }

    public function test_m1_is_active_alone_cannot_publish_an_existing_product(): void
    {
        $p = $this->product();
        $p->update(['is_active' => true]);
        $this->assertSame(['draft', false, null], [$p->fresh()->status, $p->fresh()->is_active, $p->fresh()->published_at]);
        $this->getJson('/api/products/dw-ea')->assertNotFound();

        $p->update(['status' => 'published']);
        $p->update(['is_active' => false]);
        $this->assertSame(['published', true], [$p->fresh()->status, $p->fresh()->is_active]);
    }

    public function test_m2_payload_without_external_id_never_matches_a_draft_owned_by_another(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:2']);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'slug' => 'dw-ea', 'name' => 'Takeover', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 1, 'sale_price_cents' => 1,
        ])->assertStatus(422);
        $this->assertDatabaseHas('products', ['slug' => 'dw-ea', 'name' => 'DW EA', 'external_id' => 'ea-hub:ea:2']);
    }

    public function test_m2_claiming_an_unowned_live_product_sets_only_the_external_id_and_is_logged(): void
    {
        $p = $this->product(['status' => 'published', 'external_id' => null]);
        Log::shouldReceive('warning')->once()->with('product sync: unowned live product claimed by slug', \Mockery::on(
            fn ($c) => $c['product_id'] === $p->id && $c['external_id'] === 'ea-hub:ea:1' && $c['status'] === 'published'
        ));
        Log::shouldReceive('info')->zeroOrMoreTimes();
        $before = $p->fresh()->toArray();

        $this->sync(['name' => 'Changed'])->assertSuccessful();

        $this->assertSame(['external_id' => 'ea-hub:ea:1'], array_diff_assoc($p->fresh()->toArray(), $before));
    }

    public function test_m3_publish_validates_the_current_form_not_the_saved_record(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['status' => 'in_review', 'sku' => 'T10EA-0001']);

        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->fillForm(['meta_description' => ''])->callAction('publish')
            ->assertNotified('Cannot publish. Missing: Meta description.');
        $this->assertSame('in_review', $p->fresh()->status);

        $p->update(['meta_description' => null]);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->fillForm(['meta_description' => 'Filled but not saved'])->callAction('publish');
        $this->assertSame(['published', 'Filled but not saved'], [$p->fresh()->status, $p->fresh()->meta_description]);
    }

    public function test_m4_sync_slug_rule_matches_the_backend_form(): void
    {
        foreach (['Bad_Slug', 'UPPER', 'a--b', '-a', 'a b'] as $bad) {
            $this->sync(['slug' => $bad])->assertStatus(422)->assertJsonValidationErrors('slug');
        }
        $this->sync(['slug' => 'good-slug-2'])->assertSuccessful();
    }

    public function test_m7_frozen_reimport_ignores_images_and_taxonomy_and_downloads_nothing(): void
    {
        Http::fake();
        $p = $this->product(['external_id' => 'ea-hub:ea:1', 'status' => 'published', 'thumbnail_url' => '/images/eas/dw-ea/t.jpg']);
        $before = $p->fresh()->toArray();

        $this->sync([
            'thumbnail_url' => 'https://hub.test/storage/new.jpg',
            'extended' => ['images' => [['url' => 'https://hub.test/storage/a.jpg', 'alt_text' => 'a', 'section' => 'overview']], 'description_md' => 'Plain text, no image'],
            'categories' => ['new-cat'], 'ea_categories' => ['forex-ea-mt5'], 'currency_pairs' => ['xauusd'],
        ])->assertSuccessful()->assertJsonPath('pending_draft', true);

        Http::assertNothingSent();
        $this->assertSame($before, $p->fresh()->toArray());
        $this->assertNotNull(ContentDraft::pendingFor($p));
        $this->assertSame(0, $p->eaCategories()->count() + $p->currencyPairs()->count() + $p->categories()->count());
        $this->assertDatabaseMissing('categories', ['slug' => 'new-cat']);
    }

    public function test_b3_unpublish_is_hidden_without_an_admin(): void
    {
        $p = $this->product(['status' => 'in_review']);
        $this->actingAs($admin = $this->user(true));

        $p->update(['status' => 'published']);
        $this->actingAs($admin);
        $t = Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertActionVisible('unpublish');
        $this->actingAs($this->user(false));
        $t->assertActionHidden('unpublish');
    }

    public function test_r1_bundle_publish_is_admin_only_and_the_public_api_follows(): void
    {
        $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', [
            'hub_id' => 7, 'type' => 'membership', 'name' => 'M', 'slug' => 'mem', 'checkout_product_id' => '99',
            'items' => [],
        ])->assertSuccessful();
        $bundle = Bundle::first();
        $this->getJson('/api/memberships/mem')->assertNotFound();

        try {
            $bundle->setPublished(true, $this->user(false));
            $this->fail('non-admin must be refused');
        } catch (AuthorizationException) {
        }
    }

    public function test_r1_bundle_publish_and_unpublish_actions_for_admin_only(): void
    {
        $product = $this->product(['status' => 'published']);
        $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', [
            'hub_id' => 7, 'type' => 'membership', 'name' => 'M', 'slug' => 'mem', 'checkout_product_id' => '99',
            'items' => [['ea_slug' => $product->slug, 'position' => 0]],
        ])->assertSuccessful();
        $bundle = Bundle::first();
        $this->assertFalse($bundle->is_published);
        $this->getJson('/api/memberships/mem')->assertNotFound();

        $this->actingAs($this->user(false));
        $page = Livewire::test(EditBundle::class, ['record' => $bundle->getRouteKey()]);
        $page->assertActionHidden('publish');
        $this->assertFalse($bundle->fresh()->is_published);

        $this->actingAs($this->user(true));
        $page = Livewire::test(EditBundle::class, ['record' => $bundle->getRouteKey()]);
        $page->assertActionVisible('publish')->assertActionHidden('unpublish')->callAction('publish');
        $this->assertTrue($bundle->fresh()->is_published);
        $this->getJson('/api/memberships/mem')->assertOk();

        $page->assertActionVisible('unpublish')->callAction('unpublish');
        $this->assertFalse($bundle->fresh()->is_published);
        $this->getJson('/api/memberships/mem')->assertNotFound();
    }

    public function test_r1_bundle_publish_without_product_id_is_refused_with_saved_note(): void
    {
        $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', ['hub_id' => 7, 'type' => 'bundle', 'name' => 'B', 'slug' => 'b'])->assertSuccessful();
        $bundle = Bundle::first();
        $this->actingAs($this->user(true));
        Livewire::test(EditBundle::class, ['record' => $bundle->getRouteKey()])
            ->callAction('publish')->assertNotified('Cannot publish. '.BundleResource::MSG_NO_ID);
        $this->assertFalse($bundle->fresh()->is_published);
    }

    /** Regression: the edit page crashed (500) for any record with included EAs. Renders over HTTP, then clicks the real actions. */
    public function test_r1_edit_page_renders_with_included_eas_for_bundles_and_memberships_and_actions_work(): void
    {
        $product = $this->product(['status' => 'published', 'name' => 'Included EA Name']);
        $this->actingAs($this->user(true));

        foreach (['bundle' => 'bun', 'membership' => 'mem'] as $type => $slug) {
            $this->withToken(self::KEY)->postJson('/api/internal/bundles/sync', [
                'hub_id' => $type === 'bundle' ? 1 : 2, 'type' => $type, 'name' => ucfirst($type), 'slug' => $slug, 'checkout_product_id' => '99',
                'items' => [['ea_slug' => $product->slug, 'position' => 0]],
            ])->assertSuccessful();
            $b = Bundle::where('slug', $slug)->first();

            $this->get(BundleResource::getUrl('edit', ['record' => $b]))->assertOk();

            $page = fn () => Livewire::test(EditBundle::class, ['record' => $b->getRouteKey()]);
            // The select label and search are fetched by the browser through these Livewire calls (the 500 came from here).
            $t = $page();
            $path = 'data.item_rows.'.array_key_first($t->get('data.item_rows')).'.product_id';
            $this->assertSame('Included EA Name (MT5)', $t->instance()->getFormSelectOptionLabel($path));
            $this->assertNotEmpty($t->instance()->getFormSelectSearchResults($path, 'Included'));
            $page()->assertOk()->callAction('publish')->assertHasNoErrors();
            $this->assertTrue($b->fresh()->is_published);
            $page()->assertOk()->callAction('unpublish');
            $this->assertFalse($b->fresh()->is_published);
        }
    }
}
