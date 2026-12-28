<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/** SKU-1..3. Data: products created in each test (seeded in the test DB, not production data). */
class ProductSkuTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sku-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);

        return $u;
    }

    private function product(array $o = []): Product
    {
        static $n = 0;
        $n++;

        return Product::create($o + [
            'slug' => "sku-ea-$n", 'name' => "SKU EA $n", 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'status' => 'draft',
            'meta_title' => 'T', 'meta_description' => 'D',
        ]);
    }

    private function edit(Product $p)
    {
        return Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $o + [
            'external_id' => 'ea-hub:ea:9', 'slug' => 'sync-ea', 'name' => 'Sync EA', 'version' => 'v1', 'platform' => 'MT5',
            'market' => 'XAUUSD', 'price_cents' => 4900, 'sale_price_cents' => 4900,
        ]);
    }

    public function test_ac1_column_is_nullable_and_unique(): void
    {
        $this->assertTrue(Schema::hasColumn('products', 'sku'));
        $this->assertNull($this->product()->fresh()->sku);
        $this->product(['sku' => 'T10EA-0005']);
        $this->expectException(QueryException::class);
        DB::table('products')->insert(['slug' => 'dup', 'name' => 'd', 'sku' => 'T10EA-0005', 'price_cents' => 0, 'sale_price_cents' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_ac2_normalizes_and_validates_format(): void
    {
        $this->admin();
        $p = $this->product();
        $this->edit($p)->fillForm(['sku' => ' t10ea-0012 '])->call('save')->assertHasNoFormErrors();
        $this->assertSame('T10EA-0012', $p->fresh()->sku);
        $this->edit($p)->fillForm(['sku' => 'T10EA-12345'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('T10EA-12345', $p->fresh()->sku);

        $q = $this->product();
        foreach (['T10EA-001', 'T10EA-00001', 'EA-0001', 'T10EA-0001x'] as $bad) {
            $this->edit($q)->fillForm(['sku' => $bad])->call('save')->assertHasFormErrors(['sku']);
        }
        $this->assertNull($q->fresh()->sku);
        $this->edit($q)->fillForm(['sku' => 'EA-1'])->call('save')->assertSee('Use the format T10EA-0001.');
    }

    public function test_ac3_duplicate_is_rejected(): void
    {
        $this->admin();
        $this->product(['sku' => 'T10EA-0005']);
        $b = $this->product();
        $this->edit($b)->fillForm(['sku' => 't10ea-0005'])->call('save')->assertHasFormErrors(['sku'])
            ->assertSee('This EA ID is already used by another EA.');
        $this->assertNull($b->fresh()->sku);
    }

    public function test_ac4_suggest_next_id(): void
    {
        $this->admin();
        $p = $this->product();
        $this->edit($p)->callFormComponentAction('sku', 'suggestSku')->assertFormSet(['sku' => 'T10EA-0001']);
        $this->product(['sku' => 'T10EA-0001']);
        $this->product(['sku' => 'T10EA-0007']);
        $this->product(['sku' => 'LEGACY-9']); // wrong format: not counted
        $this->edit($p)->callFormComponentAction('sku', 'suggestSku')->assertFormSet(['sku' => 'T10EA-0008']);
        $this->assertNull($p->fresh()->sku, 'nothing saved until Save');
        $this->product(['sku' => 'T10EA-9999']);
        $this->assertSame('T10EA-10000', Product::nextSku());
    }

    public function test_ac5_locked_when_published_and_model_guard_blocks_tinker(): void
    {
        $this->admin();
        $p = $this->product(['sku' => 'T10EA-0003', 'status' => 'published']);
        $this->edit($p)->assertFormFieldIsDisabled('sku')->assertSee('Locked: this EA has been published.')
            ->fillForm(['sku' => 'T10EA-0099'])->call('save');
        $this->assertSame('T10EA-0003', $p->fresh()->sku);

        $t = Product::find($p->id);
        $t->sku = 'X';
        try {
            $t->save();
            $this->fail('locked SKU changed');
        } catch (\DomainException) {
        }
        $this->assertSame('T10EA-0003', $p->fresh()->sku);

        // Legacy published_at on a draft counts as public; a never-public draft and a public EA without SKU stay editable.
        $d = $this->product(['sku' => 'T10EA-0004']);
        $d->update(['sku' => 'T10EA-0014']);
        $this->assertSame('T10EA-0014', $d->fresh()->sku);
        $legacy = $this->product(['status' => 'published']);
        $legacy->update(['sku' => 'T10EA-0015']);
        $this->assertSame('T10EA-0015', $legacy->fresh()->sku);
        $this->edit($legacy->fresh())->assertFormFieldIsDisabled('sku');
        $this->expectException(\DomainException::class);
        $legacy->fresh()->update(['sku' => 'T10EA-0016']);
    }

    public function test_ac5b_unlocked_for_draft_and_public_without_sku(): void
    {
        $this->admin();
        $this->edit($this->product(['sku' => 'T10EA-0001', 'status' => 'in_review']))->assertFormFieldIsEnabled('sku');
        $this->edit($this->product(['status' => 'published']))->assertFormFieldIsEnabled('sku');
    }

    public function test_ac6_change_ea_id_override_is_logged(): void
    {
        $admin = $this->admin();
        $this->product(['sku' => 'T10EA-0001']);
        $p = $this->product(['sku' => 'T10EA-0002', 'status' => 'published']);
        Log::spy();

        $this->edit($p)->callAction('change_sku', ['sku' => 't10ea-0001'])->assertHasActionErrors(['sku']);
        $this->edit($p)->callAction('change_sku', ['sku' => 'bad'])->assertHasActionErrors(['sku']);
        $this->assertSame('T10EA-0002', $p->fresh()->sku);

        $this->edit($p)->assertActionVisible('change_sku')->callAction('change_sku', ['sku' => 't10ea-0020'])->assertHasNoActionErrors();
        $this->assertSame('T10EA-0020', $p->fresh()->sku);
        Log::shouldHaveReceived('warning')->with('product sku changed after publish', [
            'product_id' => $p->id, 'old' => 'T10EA-0002', 'new' => 'T10EA-0020', 'user_id' => $admin->id,
        ])->once();

        $d = $this->product(['sku' => 'T10EA-0030']);
        $this->edit($d)->assertActionHidden('change_sku');
    }

    public function test_ac7_publish_guard(): void
    {
        $admin = $this->admin();
        $q = $this->product(['status' => 'in_review', 'meta_title' => '']);
        $this->edit($q)->callAction('publish')->assertNotified('Cannot publish. Missing: SEO title.');
        $this->assertSame(['in_review', null], [$q->fresh()->status, $q->fresh()->sku]);

        // An empty EA ID gets the next free one, and a later save keeps it.
        $this->product(['sku' => 'T10EA-0041']);
        $p = $this->product(['status' => 'in_review']);
        $this->edit($p)->callAction('publish')->assertFormSet(['sku' => 'T10EA-0042'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['published', 'T10EA-0042'], [$p->fresh()->status, $p->fresh()->sku]);
    }

    public function test_ac8_table_column_searchable(): void
    {
        $this->admin();
        $a = $this->product(['sku' => 'T10EA-0008']);
        $b = $this->product();
        Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$a, $b])
            ->searchTable('0008')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])
            ->searchTable('T10EA-0008')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
    }

    public function test_ac9_helper_text(): void
    {
        $this->admin();
        $this->edit($this->product())->assertSee('Public EA ID shown on the product page and in search data. Format T10EA-0001. Not the ea-hub link (external_id) and not the bestforextool checkout product/variation ID. Left empty, it gets the next free ID when you publish. Locked once the EA has been published.');
    }

    private function backfillData(): array
    {
        $this->product(['sku' => 'T10EA-0004']);
        $t = '2026-01-0';
        $ids = [];
        foreach ([['published', 3, 'C'], ['draft', 1, 'A'], ['in_review', 1, 'B']] as [$st, $d, $nm]) {
            $p = $this->product(['status' => $st, 'name' => $nm]);
            DB::table('products')->where('id', $p->id)->update(['created_at' => $t.$d.' 10:00:00']);
            $ids[$nm] = $p->id;
        }

        return $ids;
    }

    public function test_ac10_dry_run_lists_and_writes_nothing(): void
    {
        $this->backfillData();
        $this->artisan('products:assign-skus')->expectsOutputToContain('Dry run: 3 SKUs proposed, nothing written. Re-run with --apply.')
            ->expectsOutputToContain('T10EA-0007')->assertExitCode(0);
        $this->artisan('products:assign-skus', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(1, Product::whereNotNull('sku')->count());
    }

    public function test_ac11_apply_writes_the_list_in_creation_order_and_is_idempotent(): void
    {
        $ids = $this->backfillData();
        $this->artisan('products:assign-skus', ['--apply' => true])->assertExitCode(0);
        $this->assertSame('T10EA-0005', Product::find($ids['A'])->sku);
        $this->assertSame('T10EA-0006', Product::find($ids['B'])->sku, 'created_at tie broken by id');
        $this->assertSame('T10EA-0007', Product::find($ids['C'])->sku);
        $this->assertSame(4, Product::distinct('sku')->count('sku'));
        $this->artisan('products:assign-skus')->expectsOutputToContain('Dry run: 0 SKUs proposed')->assertExitCode(0);
    }

    public function test_ac12_sync_sku_suggestion(): void
    {
        $this->sync(['sku_suggestion' => 't10ea-0020'])->assertSuccessful();
        $this->assertSame('T10EA-0020', Product::where('slug', 'sync-ea')->value('sku'));

        foreach (['bad', 'T10EA-0020'] as $i => $s) { // invalid, then taken
            $this->sync(['slug' => "s$i", 'external_id' => "ea-hub:ea:$i", 'sku_suggestion' => $s])->assertSuccessful();
            $this->assertNull(Product::where('slug', "s$i")->value('sku'));
        }

        $d = $this->product(['sku' => 'T10EA-0003', 'external_id' => 'ea-hub:ea:50', 'slug' => 'keep']);
        $this->sync(['slug' => 'keep', 'external_id' => 'ea-hub:ea:50', 'sku_suggestion' => 'T10EA-0040'])->assertSuccessful();
        $this->assertSame('T10EA-0003', $d->fresh()->sku);

        $r = $this->sync(['slug' => 'raw', 'external_id' => 'ea-hub:ea:60', 'sku' => 'T10EA-0050'])->assertSuccessful();
        $r->assertJsonPath('ignored_fields', ['sku']);
        $this->assertNull(Product::where('slug', 'raw')->value('sku'));

        $f = $this->product(['status' => 'published', 'external_id' => 'ea-hub:ea:70', 'slug' => 'frozen']);
        $this->sync(['slug' => 'frozen', 'external_id' => 'ea-hub:ea:70', 'sku_suggestion' => 'T10EA-0060'])->assertJsonPath('pending_draft', true);
        $this->assertNull($f->fresh()->sku);
    }

    public function test_ac13_api_returns_sku(): void
    {
        $this->product(['slug' => 'with', 'sku' => 'T10EA-0008', 'status' => 'published']);
        $this->product(['slug' => 'without', 'status' => 'published']);
        $this->getJson('/api/products/with')->assertJsonPath('data.sku', 'T10EA-0008');
        $this->getJson('/api/products/without')->assertJsonPath('data.sku', null);
        $list = $this->getJson('/api/products')->assertOk()->json('data');
        $this->assertSame(['T10EA-0008', null], collect($list)->sortByDesc('sku')->pluck('sku')->values()->all());
    }

    public function test_fc1_digits_are_capped_and_suggest_does_not_500(): void
    {
        $this->admin();
        $long = 'T10EA-'.str_repeat('1', 20);
        $p = $this->product();
        $this->edit($p)->fillForm(['sku' => $long])->call('save')->assertHasFormErrors(['sku']);
        $this->edit($p)->fillForm(['sku' => 'T10EA-1000000'])->call('save')->assertHasFormErrors(['sku']);
        $this->edit($p)->fillForm(['sku' => 'T10EA-999999'])->call('save')->assertHasNoFormErrors();

        $this->sync(['slug' => 'cap', 'sku_suggestion' => $long])->assertSuccessful();
        $this->assertNull(Product::where('slug', 'cap')->value('sku'));
        $this->assertNull(Product::where('slug', 'cap')->value('sku'));

        // max reached: suggest shows an error notification, not a 500; the backfill fails cleanly
        $q = $this->product();
        $this->edit($q)->callFormComponentAction('sku', 'suggestSku')->assertNotified('No more EA IDs are available: the maximum of 6 digits is reached.');
        $this->artisan('products:assign-skus')->expectsOutputToContain('No more EA IDs are available')->assertExitCode(1);
    }

    public function test_fc1_change_sku_validates_empty_and_noop(): void
    {
        $admin = $this->admin();
        $p = $this->product(['sku' => 'T10EA-0002', 'status' => 'published']);
        $this->product(['sku' => 'T10EA-0001']);
        Log::spy();
        foreach (['', '  ', 'bad', 'T10EA-0001', 'T10EA-'.str_repeat('1', 20)] as $bad) {
            try {
                $p->changeSku($bad, $admin);
                $this->fail("accepted '$bad'");
            } catch (\InvalidArgumentException) {
            }
        }
        $p->changeSku('t10ea-0002', $admin); // same value: no-op
        Log::shouldNotHaveReceived('warning');
        $this->assertSame('T10EA-0002', $p->fresh()->sku);
    }

    public function test_fc1_table_shows_dash_for_empty_sku(): void
    {
        $this->admin();
        $this->product();
        Livewire::test(ListProducts::class)->assertSee('—');
    }
}
