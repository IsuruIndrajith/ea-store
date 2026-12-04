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

    public static function stripCases(): array
    {
        return [
            ['one-shoot-ai-mt5-v616', 'one-shoot-ai-mt5'],
            ['one-shoot-ai-mt5-v123', 'one-shoot-ai-mt5'],
            ['v2-gold-ea', 'gold-ea'],
            ['gold-ea-version-6', 'gold-ea'],
            ['gold-ea-ver-2-pro', 'gold-ea-pro'],
            ['gold-scalper-2000', 'gold-scalper-2000'],
            ['ai-3-pairs', 'ai-3-pairs'],
            ['one-shoot-ai-mt5', 'one-shoot-ai-mt5'],
            ['vector-ea', 'vector-ea'],
            ['ea-v2gold', 'ea-v2gold'],
            ['verify-ea-2', 'verify-ea-2'],
        ];
    }

    /** @dataProvider stripCases */
    #[DataProvider('stripCases')]
    public function test_strip_table(string $in, string $out): void
    {
        $this->assertSame($out, SlugVersion::strip($in));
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
