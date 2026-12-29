<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\SignalsRelationManager;
use App\Models\Product;
use App\Models\ProductSignal;
use App\Models\User;
use App\Services\Mql5Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SignalRankingsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function sync(array $signals, string $slug = 'qa-ea', array $extra = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'slug' => $slug, 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'signals' => $signals,
        ] + $extra);
    }

    private function sig(string $slug, array $a = [], bool $active = true): ProductSignal
    {
        $p = Product::create(['slug' => $slug, 'name' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => $active]);

        return $p->signals()->create($a + ['mql5_signal_id' => crc32($slug), 'is_primary' => true]);
    }

    // ── sync ──
    public function test_sync_upserts_keeps_editor_fields_deletes_missing_and_sets_primary(): void
    {
        $this->sync([['mql5_signal_id' => 11], ['mql5_signal_id' => 22]])->assertSuccessful();
        $p = Product::where('slug', 'qa-ea')->first();
        $this->assertSame([11, 22], $p->signals()->orderBy('mql5_signal_id')->pluck('mql5_signal_id')->all());
        $this->assertSame(11, $p->signals()->where('is_primary', true)->value('mql5_signal_id'));

        $p->signals()->where('mql5_signal_id', 22)->update(['max_drawdown_pct' => 7.5]);
        $this->sync([['mql5_signal_id' => 22], ['mql5_signal_id' => 33]])->assertSuccessful();
        $this->assertSame([22, 33], $p->signals()->orderBy('mql5_signal_id')->pluck('mql5_signal_id')->all());
        $this->assertSame(7.5, $p->signals()->where('mql5_signal_id', 22)->first()->max_drawdown_pct);
        $this->assertSame(22, $p->signals()->where('is_primary', true)->value('mql5_signal_id'));
    }

    public function test_sync_without_signals_key_leaves_rows_and_published_product_is_synced_too(): void
    {
        $this->sync([['mql5_signal_id' => 11]]);
        $p = Product::where('slug', 'qa-ea')->first();
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', ['slug' => 'qa-ea', 'name' => 'QA EA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1])->assertSuccessful();
        $this->assertSame(1, $p->signals()->count());

        $p->forceFill(['status' => 'published', 'is_active' => true])->saveQuietly();
        $this->sync([['mql5_signal_id' => 99]])->assertJsonPath('pending_draft', true);
        $this->assertSame([99], $p->signals()->pluck('mql5_signal_id')->all());
    }

    public function test_sync_rejects_bad_signal_ids(): void
    {
        $this->sync([['mql5_signal_id' => 'abc']])->assertStatus(422);
    }

    // ── parser / refresh ──
    public function test_parser_reads_fixture(): void
    {
        $d = Mql5Widget::parse(file_get_contents(base_path('tests/fixtures/mql5_widget.html')));
        $this->assertSame(1581.94, $d['growth_pct']);
        $this->assertSame(145, $d['trades']);
        $this->assertSame(1229.02, $d['equity']);
        $this->assertSame('USD', $d['currency']);
        $this->assertSame([1, 1, 2, 18, 15, 13, 16, 19, 24, 32, 42, 42, 41, 49, 55, 58, 56, 56], $d['curve']);
    }

    public function test_refresh_stores_values_and_failure_keeps_old(): void
    {
        $s = $this->sig('a');
        Http::fake([
            '*/widget/new/signal' => Http::response(['id' => '7fnq', 'title' => 'x']),
            '*/widget/signal/7fnq' => Http::response(file_get_contents(base_path('tests/fixtures/mql5_widget.html'))),
        ]);
        $this->assertTrue(app(Mql5Widget::class)->refresh($s));
        $s->refresh();
        $this->assertSame('7fnq', $s->widget_id);
        $this->assertSame(1581.94, $s->growth_pct);
        $this->assertNotNull($s->widget_fetched_at);
        $this->assertNull($s->stats_updated_at);
    }

    public function test_refresh_failure_keeps_old_values(): void
    {
        $s = $this->sig('a', ['widget_id' => '7fnq', 'growth_pct' => 12.5]);
        Http::fake(['*' => Http::response('boom', 500)]);
        $this->assertFalse(app(Mql5Widget::class)->refresh($s));
        $this->assertSame(12.5, $s->fresh()->growth_pct);
    }

    public function test_dead_widget_id_is_cleared_but_values_kept(): void
    {
        $s = $this->sig('a', ['widget_id' => 'dead', 'growth_pct' => 12.5]);
        Http::fake(['*' => Http::response('', 404)]);
        $this->assertFalse(app(Mql5Widget::class)->refresh($s));
        $s->refresh();
        $this->assertNull($s->widget_id);
        $this->assertSame(12.5, $s->growth_pct);
    }

    public function test_refresh_unparseable_page_keeps_old_values(): void
    {
        $s = $this->sig('a', ['widget_id' => '7fnq', 'growth_pct' => 12.5]);
        Http::fake(['*' => Http::response('<html>no data</html>')]);
        $this->assertFalse(app(Mql5Widget::class)->refresh($s));
        $this->assertSame(12.5, $s->fresh()->growth_pct);
    }

    public function test_command_skips_failures(): void
    {
        $this->sig('a');
        Http::fake(['*' => Http::response('', 500)]);
        $this->artisan('signals:refresh --pause=0')->expectsOutput('Refreshed 0, failed 1.')->assertSuccessful();
    }

    // ── model ──
    public function test_editor_change_stamps_stats_updated_at_and_one_primary(): void
    {
        $s = $this->sig('a');
        $this->assertNull($s->stats_updated_at);
        $s->update(['profit_factor' => 2]);
        $this->assertNotNull($s->fresh()->stats_updated_at);
        $b = $s->product->signals()->create(['mql5_signal_id' => 5, 'is_primary' => true]);
        $this->assertFalse($s->fresh()->is_primary);
        $this->assertTrue($b->fresh()->is_primary);
    }

    public function test_score_math_and_nulls(): void
    {
        $this->assertNull((new ProductSignal)->score());
        $s = new ProductSignal(['max_drawdown_pct' => 10, 'monthly_gain_pct' => 5, 'profit_factor' => 3, 'recovery_factor' => 10, 'weeks' => 104,
            'monthly_returns' => ['2026' => ['1' => 1, '2' => -1, '3' => 2, '4' => 3]]]);
        // .3*.5 + .2*.8 + .15*1 + .15*1 + .1*1 + .1*.75 = .15+.16+.15+.15+.1+.075 = .785
        $this->assertSame(79, $s->score());
        $this->assertSame(50, (int) round($s->scoreParts()['return_vs_drawdown'] * 100));
        $this->assertSame(3, (new ProductSignal(['profit_factor' => 1.4]))->score()); // .15 * .2, other parts 0
    }

    public function test_days_and_average_monthly_gain(): void
    {
        $s = new ProductSignal(['growth_pct' => 1703, 'weeks' => 51]);
        $this->assertSame(357, $s->daysInHistory());
        $this->assertSame(27.96, $s->monthlyGain());
        $s->monthly_gain_pct = 12.5; // a typed value never replaces the calculated average
        $this->assertSame(27.96, $s->monthlyGain());
        $this->assertSame(12.5, (new ProductSignal(['monthly_gain_pct' => 12.5, 'weeks' => 51]))->monthlyGain());
        $this->assertNull((new ProductSignal(['monthly_gain_pct' => 42.69, 'growth_pct' => 103.44, 'weeks' => 1]))->monthlyGain());

        // Weeks keep counting from the edit to the last refresh, never backwards.
        $s = new ProductSignal(['growth_pct' => 50, 'weeks' => 10, 'stats_updated_at' => '2026-12-01', 'widget_fetched_at' => '2026-12-11']);
        $this->assertSame(80, $s->daysInHistory());
        $s->widget_fetched_at = '2026-11-01';
        $this->assertSame(70, $s->daysInHistory());

        // An imported history knows its own start date.
        $s = new ProductSignal(['weeks' => 1, 'growth_history' => [[0, '2026-09-24', 0], [9, '2026-12-03', 40]]]);
        $this->assertSame(70, $s->daysInHistory());

        // Too young, unknown age, or a lost account: no average.
        $this->assertNull((new ProductSignal(['growth_pct' => 65.6, 'weeks' => 3]))->monthlyGain());
        $this->assertNull((new ProductSignal(['growth_pct' => 65.6]))->monthlyGain());
        $this->assertNull((new ProductSignal(['growth_pct' => -100, 'weeks' => 20]))->monthlyGain());
    }

    public function test_api_sends_days_and_sorts_by_the_calculated_values(): void
    {
        $this->sig('slow', ['growth_pct' => 20, 'weeks' => 52]);
        $this->sig('fast', ['growth_pct' => 90, 'weeks' => 20]);
        $slugs = fn ($q) => array_column(array_column($this->getJson("/api/signal-rankings?sort=$q")->json('data'), 'product'), 'slug');
        $this->assertSame(['fast', 'slow'], $slugs('monthly_gain'));
        $this->assertSame(['slow', 'fast'], $slugs('weeks'));
        $this->getJson('/api/signal-rankings/slow')->assertJsonPath('data.days', 364)->assertJsonPath('data.monthly_gain_pct', 1.54);
    }

    // ── API ──
    public function test_list_sorts_nulls_last_hides_unpublished_and_has_no_mql5(): void
    {
        $this->sig('low', ['max_drawdown_pct' => 30, 'profit_factor' => 1.2, 'growth_pct' => 5, 'curve' => [1, 2], 'widget_id' => 'zzz']);
        $this->sig('high', ['max_drawdown_pct' => 5, 'profit_factor' => 2.5, 'growth_pct' => 50]);
        $this->sig('none', []);
        $this->sig('hidden', ['max_drawdown_pct' => 1, 'profit_factor' => 9], false);

        $r = $this->getJson('/api/signal-rankings')->assertOk();
        $this->assertSame(['high', 'low', 'none'], array_column(array_column($r->json('data'), 'product'), 'slug'));
        $this->assertSame([1, 2, 3], array_column($r->json('data'), 'rank'));
        $this->assertNull($r->json('data.2.score'));
        $this->assertSame('score', $r->json('meta.sort'));
        $this->assertStringNotContainsStringIgnoringCase('mql5', $r->getContent());
        $this->assertStringNotContainsString('zzz', $r->getContent());

        $slugs = fn ($q) => array_column(array_column($this->getJson("/api/signal-rankings?sort=$q")->json('data'), 'product'), 'slug');
        $this->assertSame(['high', 'low', 'none'], $slugs('drawdown'));
        $this->assertSame(['high', 'low', 'none'], $slugs('growth'));
        $this->getJson('/api/signal-rankings?sort=bogus')->assertStatus(422);
    }

    public function test_detail_has_breakdown_rank_and_404s(): void
    {
        $this->sig('low', ['max_drawdown_pct' => 30, 'profit_factor' => 1.2]);
        $this->sig('high', ['max_drawdown_pct' => 5, 'profit_factor' => 2.5, 'symbols' => ['XAUUSD'], 'equity' => 10, 'currency' => 'USD']);
        $this->sig('hidden', ['max_drawdown_pct' => 1], false);
        Product::create(['slug' => 'nosig', 'name' => 'n', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'is_active' => true]);

        $r = $this->getJson('/api/signal-rankings/low')->assertOk();
        $this->assertSame(2, $r->json('data.rank'));
        $this->assertSame(['return_vs_drawdown', 'drawdown', 'profit_factor', 'recovery_factor', 'track_record', 'consistency'], array_keys($r->json('data.score_breakdown')));
        $this->assertArrayHasKey('buy_url', $r->json('data.product'));
        $this->assertSame('https://www.mql5.com/en/signals/'.crc32('low'), $r->json('data.signal_url'));
        $this->getJson('/api/signal-rankings/hidden')->assertNotFound();
        $this->getJson('/api/signal-rankings/nosig')->assertNotFound();
        $this->getJson('/api/signal-rankings/nope')->assertNotFound();
    }

    public function test_filament_relation_manager_renders_and_refreshes(): void
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
        $s = $this->sig('a');
        Http::fake([
            '*/widget/new/signal' => Http::response(['id' => '7fnq']),
            '*/widget/signal/7fnq' => Http::response(file_get_contents(base_path('tests/fixtures/mql5_widget.html'))),
        ]);
        Livewire::test(SignalsRelationManager::class, ['ownerRecord' => $s->product, 'pageClass' => EditProduct::class])
            ->assertSuccessful()->callTableAction('refresh', $s)
            ->mountTableAction('edit', $s->fresh())->assertSee('Shown on the site: monthly gain n/a, n/a days in history.');
        $this->assertSame(145, $s->fresh()->trades);
    }

    public function test_detail_exposes_product_robots(): void
    {
        $this->sig('seo-ea')->product->update(['robots' => 'noindex,follow']);
        $this->getJson('/api/signal-rankings/seo-ea')->assertOk()->assertJsonPath('data.product.robots', 'noindex,follow');
    }

    public function test_product_live_signal_url_only_with_primary_signal(): void
    {
        $this->sig('with-sig');
        Product::create(['slug' => 'no-sig', 'name' => 'n', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => true]);
        $this->getJson('/api/products/with-sig')->assertOk()->assertJsonPath('data.live_signal_url', '/live-signal-ea/with-sig');
        $this->getJson('/api/products/no-sig')->assertOk()->assertJsonPath('data.live_signal_url', null);
        $this->getJson('/api/products')->assertOk()->assertJsonFragment(['live_signal_url' => '/live-signal-ea/with-sig']);
    }
}
