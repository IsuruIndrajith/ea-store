<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        $this->sync()->assertStatus(422)->assertExactJson(['message' => 'Slug already used by another product.']);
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

    public function test_ac11_draft_reimport_updates_untouched_fields_and_skips_locked_ones(): void
    {
        $this->product(['external_id' => 'ea-hub:ea:1', 'locked_fields' => ['meta_title']]);

        $r = $this->sync(['name' => 'New name'])->assertSuccessful();

        $this->assertDatabaseHas('products', ['name' => 'New name', 'meta_title' => 'SEO title', 'meta_description' => 'Hub desc', 'status' => 'draft']);
        $this->assertContains('meta_title', $r->json('skipped_locked'));
    }

    /** @dataProvider frozenStatuses */
    public function test_gate1_reimport_into_in_review_or_published_changes_nothing(string $status): void
    {
        $p = $this->product(['external_id' => 'ea-hub:ea:1', 'status' => $status]);
        $before = $p->fresh()->toArray();

        $r = $this->sync(['name' => 'Hub changed', 'meta_description' => 'Hub changed', 'price_cents' => 1, 'status' => 'published'])->assertSuccessful();

        $this->assertSame($before, $p->fresh()->toArray());
        $r->assertJsonPath('frozen', true);
    }

    public static function frozenStatuses(): array
    {
        return [['in_review'], ['published']];
    }

    public function test_frozen_product_still_gets_its_external_id_on_first_claim(): void
    {
        $this->product(['status' => 'published', 'external_id' => null]);
        $this->sync(['name' => 'Hub changed'])->assertSuccessful();
        $this->assertDatabaseHas('products', ['slug' => 'dw-ea', 'external_id' => 'ea-hub:ea:1', 'name' => 'DW EA', 'status' => 'published']);
    }

    // ─── AC13-15 transitions ─────────────────────────────────────────────────

    public function test_ac14_admin_walks_draft_to_review_to_published_to_draft(): void
    {
        $admin = $this->user(true);
        $p = $this->product();

        $p->transitionTo('in_review', $admin);
        $p->transitionTo('published', $admin);
        $this->assertTrue($p->fresh()->is_active);
        $this->assertNotNull($p->fresh()->published_at);
        $p->transitionTo('draft', $admin);
        $this->assertFalse($p->fresh()->is_active);
        $this->assertNotNull($p->fresh()->published_at);
    }

    public function test_ac14_draft_cannot_go_straight_to_published_and_no_other_jump_exists(): void
    {
        $admin = $this->user(true);
        $p = $this->product();
        try {
            $p->transitionTo('published', $admin);
            $this->fail('draft -> published must be refused');
        } catch (\DomainException) {
        }
        $this->assertSame('draft', $p->fresh()->status);

        $p->transitionTo('in_review', $admin);
        $p->transitionTo('draft', $admin);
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
        $p = $this->product(['status' => 'in_review', 'meta_title' => null, 'meta_description' => '   ']);
        try {
            $p->transitionTo('published', $admin);
            $this->fail('should be blocked');
        } catch (\DomainException $e) {
            $this->assertSame('Cannot publish. Missing: SEO title, Meta description.', $e->getMessage());
        }
        $this->assertSame('in_review', $p->fresh()->status);

        $p->update(['meta_title' => 'T']);
        $this->expectExceptionMessage('Cannot publish. Missing: Meta description.');
        $p->fresh()->transitionTo('published', $admin);
    }

    public function test_ac15_publish_action_shows_the_notification_and_keeps_status(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['status' => 'in_review', 'meta_description' => null]);

        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->callAction('publish')
            ->assertNotified('Cannot publish. Missing: Meta description.');

        $this->assertSame('in_review', $p->fresh()->status);
    }

    public function test_ac14_filament_actions_follow_status_and_publish_works(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product();
        $page = fn () => Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);

        $page()->assertActionVisible('submit_for_review')->assertActionHidden('publish')->assertActionHidden('unpublish');
        $page()->callAction('submit_for_review');
        $this->assertSame('in_review', $p->fresh()->status);
        $page()->assertActionVisible('publish')->assertActionVisible('back_to_draft')->callAction('publish');
        $this->assertSame('published', $p->fresh()->status);
        $this->getJson('/api/products/dw-ea')->assertOk();
        $page()->assertActionVisible('unpublish')->assertActionHidden('publish')->callAction('unpublish');
        $this->assertSame('draft', $p->fresh()->status);
    }

    // ─── AC16 slug ───────────────────────────────────────────────────────────

    public function test_ac16_slug_editable_before_first_publish_and_locks_itself(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product();
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->fillForm(['slug' => 'new-slug'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('new-slug', $p->fresh()->slug);
        $this->assertContains('slug', $p->fresh()->locked_fields);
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

    public function test_ac16_slug_is_disabled_after_first_publish_even_when_unpublished_again(): void
    {
        $this->actingAs($this->user(true));
        $p = $this->product(['status' => 'published']);
        $p->update(['status' => 'draft']);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->assertFormFieldIsDisabled('slug')
            ->assertSee('The URL is fixed after first publish. Ask an admin to add a redirect if it must change.');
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
}
