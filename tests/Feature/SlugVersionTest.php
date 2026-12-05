<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Product;
use App\Models\Redirect;
use App\Models\SetReview;
use App\Models\User;
use App\Support\SlugVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Data: products and redirects created in each test (seeded, not production data). */
class SlugVersionTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, array $o = []): Product
    {
        return Product::create($o + [
            'slug' => $slug, 'name' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'status' => 'draft',
            'meta_title' => 't', 'meta_description' => 'd',
        ]);
    }

    private function live(string $slug): Product
    {
        return $this->product($slug, ['status' => 'published']);
    }

    private function redirects(): array
    {
        return Redirect::orderBy('from_path')->pluck('to_path', 'from_path')->all();
    }

    /** Same table as ea-hub EaManagementTest::slugCases, as slugs (Str::slug of the name). */
    public static function stripCases(): array
    {
        return [
            ['one-shoot-ai-mt5-v616', 'one-shoot-ai-mt5'],
            ['gold-ea-v6-mt5', 'gold-ea-mt5'],
            ['gold-ea-v123', 'gold-ea'],
            ['gold-ea-version-6', 'gold-ea'],
            ['gold-ea-ver-2', 'gold-ea'],
            ['gold-ea-v6-16', 'gold-ea'],
            ['gold-ea-v-616', 'gold-ea'],
            ['v2-trend', 'v2-trend'],
            ['v3-killer', 'v3-killer'],
            ['pro-v8-engine', 'pro-v8-engine'],
            ['gold-scalper-2000', 'gold-scalper-2000'],
            ['ai-3-pairs', 'ai-3-pairs'],
            ['forex-4-hour', 'forex-4-hour'],
            ['pro-ea-20', 'pro-ea-20'],
            ['trade-mt5-robot', 'trade-mt5-robot'],
            ['vector-ea', 'vector-ea'],
            ['verify-ea-2', 'verify-ea-2'],
        ];
    }

    #[DataProvider('stripCases')]
    public function test_strip_table(string $in, string $out): void
    {
        $this->assertSame($out, SlugVersion::strip($in));
    }

    public function test_pattern_list_matches_the_hub_copy(): void
    {
        // Same hash is asserted in ea-hub EaManagementTest. Change both copies together.
        $this->assertSame('9bbeb713729d7bd306681d9585524f636c003b01', sha1(json_encode(config('slugs.version_patterns'))));
    }

    public function test_new_product_on_an_old_redirect_path_wins(): void
    {
        $p = $this->live('x-v1');
        $p->update(['slug' => 'x']);
        $this->assertSame(['/product/x-v1' => '/product/x'], $this->redirects());

        $this->product('x-v1'); // a different product takes the old path
        $this->assertSame([], $this->redirects());

        $d = $this->product('y');
        Redirect::create(['from_path' => '/product/z', 'to_path' => '/product/y']);
        $d->update(['slug' => 'z']); // a draft renamed onto a redirect path
        $this->assertSame([], $this->redirects());
    }

    public function test_command_treats_redirect_paths_as_available(): void
    {
        Redirect::create(['from_path' => '/product/foo', 'to_path' => '/product/bar']);
        $this->product('foo-v2');
        Artisan::call('products:strip-slug-versions', ['--apply' => true]);
        $this->assertDatabaseHas('products', ['slug' => 'foo']);
        $this->assertSame([], $this->redirects());
    }

    public function test_published_product_with_null_published_at_gets_a_301_from_command_and_editor(): void
    {
        $a = $this->live('legacy-a-v1');
        $b = $this->live('legacy-b-v2');
        Product::whereIn('id', [$a->id, $b->id])->update(['published_at' => null]); // legacy rows

        Artisan::call('products:strip-slug-versions', ['--apply' => true]);
        $this->assertSame('legacy-a', $a->fresh()->slug);
        $this->assertSame('/product/legacy-a', $this->redirects()['/product/legacy-a-v1']);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        Livewire::test(EditProduct::class, ['record' => $b->fresh()->getRouteKey()])
            ->fillForm(['slug' => 'renamed-b'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('/product/renamed-b', $this->redirects()['/product/legacy-b-v2'] ?? $this->redirects()['/product/legacy-b']);
    }

    public function test_set_review_sync_survives_a_store_rename_and_never_duplicates(): void
    {
        config(['services.ea_store.internal_key' => 'k']);
        $p = $this->live('a-v1');
        $p->update(['external_id' => 'ea-hub:ea:7']);
        $send = fn () => $this->withToken('k')->postJson('/api/internal/set-reviews/sync', [
            'external_id' => 'ea-hub:ea:7', 'product_slug' => 'a-v1', 'slug' => 'a-v1-settings-guide', 'h1' => 'H',
        ]);
        $send()->assertSuccessful();
        $id = SetReview::first()->id;

        $p->update(['slug' => 'a']); // store rename; the hub still sends the old slug
        $send()->assertSuccessful();

        $this->assertSame(1, SetReview::count());
        $this->assertSame($id, SetReview::first()->id);
        $this->assertSame('a', SetReview::first()->product_slug);
        $this->assertSame($p->id, SetReview::first()->product_id);
    }

    public function test_hub_resync_with_the_old_slug_after_apply_claims_the_same_product(): void
    {
        config(['services.ea_store.internal_key' => 'k']);
        $legacy = $this->live('legacy-mt5-v13'); // external_id NULL, as on the dev DB

        $this->artisan('products:strip-slug-versions', ['--apply' => true])
            ->expectsOutputToContain('legacy-mt5-v13')
            ->assertSuccessful();
        $this->assertSame('legacy-mt5', $legacy->fresh()->slug);

        $this->withToken('k')->postJson('/api/internal/products/sync', [
            'external_id' => 'ea-hub:ea:5', 'slug' => 'legacy-mt5-v13', 'name' => 'Legacy', 'version' => 'v13', 'platform' => 'MT5',
            'market' => 'XAUUSD', 'price_cents' => 4900, 'sale_price_cents' => 4900,
        ])->assertSuccessful();

        $this->assertSame(1, Product::count());
        $this->assertSame('ea-hub:ea:5', $legacy->fresh()->external_id);
        $this->assertSame(['/product/legacy-mt5-v13' => '/product/legacy-mt5'], $this->redirects());

        $send = fn () => $this->withToken('k')->postJson('/api/internal/set-reviews/sync', [
            'external_id' => 'ea-hub:ea:5', 'product_slug' => 'legacy-mt5-v13', 'slug' => 'legacy-mt5-v13-settings-guide', 'h1' => 'H',
        ]);
        $send()->assertSuccessful();
        $send()->assertSuccessful();
        $this->assertSame(1, SetReview::count());
        $this->assertSame($legacy->id, SetReview::first()->product_id);
    }

    private function hubSync(array $o)
    {
        config(['services.ea_store.internal_key' => 'k']);

        return $this->withToken('k')->postJson('/api/internal/products/sync', $o + [
            'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD', 'price_cents' => 4900, 'sale_price_cents' => 4900,
        ]);
    }

    public function test_r3_old_url_of_a_product_owned_by_another_external_id_returns_422_and_keeps_the_301(): void
    {
        $owned = $this->live('owned-v1');
        $owned->update(['external_id' => 'ea-hub:ea:1']);
        $owned->update(['slug' => 'owned']);

        $this->hubSync(['external_id' => 'ea-hub:ea:99', 'slug' => 'owned-v1'])
            ->assertStatus(422)->assertJsonPath('suggested_slug', 'owned-v1-2');

        $this->assertSame(1, Product::count());
        $this->assertSame('ea-hub:ea:1', $owned->fresh()->external_id);
        $this->assertSame(['/product/owned-v1' => '/product/owned'], $this->redirects());
    }

    public function test_r1_set_review_sync_by_another_external_id_never_attaches_through_a_redirect(): void
    {
        config(['services.ea_store.internal_key' => 'k']);
        $owned = $this->live('owned-v1');
        $owned->update(['external_id' => 'ea-hub:ea:1']);
        $owned->update(['slug' => 'owned']);
        $sr = SetReview::create(['product_id' => $owned->id, 'product_slug' => 'owned', 'slug' => 'owned-guide', 'h1' => 'MINE', 'is_published' => false]);

        $this->withToken('k')->postJson('/api/internal/set-reviews/sync', [
            'external_id' => 'ea-hub:ea:98', 'product_slug' => 'owned-v1', 'slug' => 'other-guide', 'h1' => 'INJECTED',
        ])->assertSuccessful();

        $this->assertSame('MINE', $sr->fresh()->h1);
        $this->assertSame(2, SetReview::count());
        $this->assertNull(SetReview::where('h1', 'INJECTED')->first()->product_id);
    }

    public function test_r2_manual_redirect_does_not_hand_an_unrelated_product_to_a_hub_ea(): void
    {
        $this->live('unrelated'); // external_id NULL
        Redirect::create(['from_path' => '/product/discontinued', 'to_path' => '/product/unrelated']);

        $this->hubSync(['external_id' => 'ea-hub:ea:77', 'slug' => 'discontinued'])->assertSuccessful();

        $this->assertNull(Product::where('slug', 'unrelated')->first()->external_id);
        $this->assertSame('ea-hub:ea:77', Product::where('slug', 'discontinued')->first()->external_id);
    }

    public function test_apply_table_shows_old_slug_in_the_old_column(): void
    {
        $this->live('tbl-v1');
        Artisan::call('products:strip-slug-versions', ['--apply' => true]);
        $this->assertMatchesRegularExpression('/\|\s*\d+\s*\|\s*published\s*\|\s*tbl-v1\s*\|\s*tbl\s*\|\s*renamed/', Artisan::output());
    }

    public function test_patterns_come_from_config(): void
    {
        config(['slugs.version_patterns' => []]);
        $this->assertSame('a-v1', SlugVersion::strip('a-v1'));
    }

    // ─── redirects from the model event ──────────────────────────────────────

    public function test_published_slug_change_creates_301_and_draft_does_not(): void
    {
        $p = $this->live('a-v1');
        $p->update(['slug' => 'a']);
        $this->assertSame(['/product/a-v1' => '/product/a'], $this->redirects());
        $this->assertSame(301, Redirect::first()->status_code);

        $d = $this->product('d-v1');
        $d->update(['slug' => 'd']);
        $this->assertCount(1, Redirect::all());
    }

    public function test_no_chains_and_no_loops(): void
    {
        $p = $this->live('a');
        $p->update(['slug' => 'b']);
        $p->update(['slug' => 'c']);
        $this->assertSame(['/product/a' => '/product/c', '/product/b' => '/product/c'], $this->redirects());

        $p->update(['slug' => 'a']); // back to the start
        $this->assertSame(['/product/b' => '/product/a', '/product/c' => '/product/a'], $this->redirects());
        $this->assertFalse(Redirect::whereColumn('from_path', 'to_path')->exists());
    }

    public function test_slug_change_keeps_set_review_linked(): void
    {
        $p = $this->live('a-v1');
        SetReview::create(['product_slug' => 'a-v1', 'slug' => 'a-settings']);
        $p->update(['slug' => 'a']);
        $this->assertSame('a', $p->fresh()->setReview->product_slug);
    }

    public function test_editor_changes_published_slug_in_filament_and_gets_a_redirect(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        $p = $this->live('a-v1');
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->fillForm(['slug' => 'a'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('a', $p->fresh()->slug);
        $this->assertSame(['/product/a-v1' => '/product/a'], $this->redirects());
        $this->getJson('/api/redirects')->assertOk()->assertJsonPath('data.0.from', '/product/a-v1')->assertJsonPath('data.0.to', '/product/a');
    }

    public function test_api_exposes_only_the_current_slug(): void
    {
        $p = $this->live('a-v1');
        $p->update(['slug' => 'a']);
        $this->getJson('/api/products/a')->assertOk();
        $this->getJson('/api/products/a-v1')->assertNotFound();
    }

    // ─── command ─────────────────────────────────────────────────────────────

    public function test_command_defaults_to_dry_run_and_lists_collisions(): void
    {
        $this->live('one-shoot-ai-mt5-v616');
        $this->product('taken-v2');
        $this->product('taken');
        $this->product('twin-v1');
        $this->product('twin-v2');
        $this->product('plain');

        $this->artisan('products:strip-slug-versions')
            ->expectsOutputToContain('one-shoot-ai-mt5-v616')
            ->expectsOutputToContain('slug already used by another product')
            ->expectsOutputToContain('two products propose the same slug')
            ->assertSuccessful();
        $this->assertDatabaseHas('products', ['slug' => 'one-shoot-ai-mt5-v616']);
        $this->assertSame(0, Redirect::count());

        $this->artisan('products:strip-slug-versions', ['--apply' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseHas('products', ['slug' => 'one-shoot-ai-mt5-v616']);
    }

    public function test_command_apply_renames_safe_ones_skips_collisions_and_redirects_published(): void
    {
        $this->live('one-shoot-ai-mt5-v616');
        $this->product('draft-ea-v2');
        $this->product('taken-v2');
        $this->product('taken');
        $this->product('twin-v1');
        $this->product('twin-v2');

        Artisan::call('products:strip-slug-versions', ['--apply' => true]);

        $slugs = Product::pluck('slug')->all();
        $this->assertContains('one-shoot-ai-mt5', $slugs);
        $this->assertContains('draft-ea', $slugs);
        foreach (['taken-v2', 'taken', 'twin-v1', 'twin-v2'] as $kept) {
            $this->assertContains($kept, $slugs);
        }
        $this->assertSame(['/product/one-shoot-ai-mt5-v616' => '/product/one-shoot-ai-mt5'], $this->redirects());

        Artisan::call('products:strip-slug-versions', ['--apply' => true]); // idempotent
        $this->assertCount(1, Redirect::all());
    }
}
