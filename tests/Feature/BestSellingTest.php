<?php

namespace Tests\Feature;

use App\Filament\Resources\EaCategoryResource\Pages\EditEaCategory;
use App\Filament\Resources\EaCategoryResource\RelationManagers\ProductsRelationManager;
use App\Models\EaCategory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BestSellingTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, array $o = []): Product
    {
        return Product::create($o + [
            'slug' => $slug, 'name' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'is_active' => true,
        ]);
    }

    private function category(): EaCategory
    {
        return EaCategory::where('slug', EaCategory::BEST_SELLING)->firstOrFail();
    }

    private function slugs(string $query): array
    {
        return array_column($this->getJson('/api/products?'.$query)->assertOk()->json('data'), 'slug');
    }

    public function test_admin_adds_and_orders_tools_and_the_api_follows_that_order(): void
    {
        [$a, $b, $c] = [$this->product('a', ['reviews' => 9]), $this->product('b'), $this->product('c')];
        $this->product('other');
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
        $cat = $this->category();

        $page = Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $cat, 'pageClass' => EditEaCategory::class]);
        foreach ([$a, $b, $c] as $p) {
            $page->callTableAction('attach', data: ['recordId' => $p->id])->assertHasNoTableActionErrors();
        }
        $this->assertSame([1, 2, 3], $cat->products()->orderBy('position')->pluck('position')->map(intval(...))->all());
        $page->call('reorderTable', [$c->id, $a->id, $b->id]);

        // Off until the admin turns it on: no public category and no tools.
        $this->assertNotContains('best-selling', array_column($this->getJson('/api/ea-categories')->json('data'), 'slug'));
        $this->assertSame([], $this->slugs('ea_category=best-selling&page=1&per_page=5'));

        $cat->update(['is_active' => true]);
        $this->assertSame(['c', 'a', 'b'], $this->slugs('ea_category=best-selling&page=1&per_page=5'));

        // A tool added later goes last, an unpublished one is not listed, and a visitor's own sort still wins.
        $cat->products()->attach($this->product('late', ['reviews' => 99, 'sale_price_cents' => 1]));
        $cat->products()->attach($this->product('off', ['is_active' => false]));
        $this->assertSame(['c', 'a', 'b', 'late'], $this->slugs('ea_category=best-selling'));
        $this->assertSame('late', $this->slugs('ea_category=best-selling&sort=price-asc')[0]);

        $page->callTableAction('detach', $c);
        $this->assertSame(['a', 'b', 'late'], $this->slugs('ea_category=best-selling'));
    }

    public function test_the_list_is_only_offered_on_the_best_selling_category_and_to_admins(): void
    {
        $sees = fn (EaCategory $c) => ProductsRelationManager::canViewForRecord($c, EditEaCategory::class);
        $u = User::factory()->create();
        $this->actingAs($u);
        $this->assertFalse($sees($this->category()));
        $u->forceFill(['is_admin' => true])->save();
        $this->assertTrue($sees($this->category()));
        $this->assertFalse($sees(EaCategory::where('slug', 'forex-ea')->first()));
    }

    public function test_an_active_but_empty_list_is_not_public(): void
    {
        $this->category()->update(['is_active' => true]);
        $listed = fn () => [
            in_array('best-selling', array_column($this->getJson('/api/ea-categories')->json('data'), 'slug'), true),
            in_array('/best-selling', array_column($this->getJson('/api/sitemap')->json('data'), 'path'), true),
        ];
        $this->category()->products()->attach($p = $this->product('a', ['is_active' => false]));
        $this->assertSame([false, false], $listed());
        $p->update(['status' => 'published']);
        $this->assertSame([true, true], $listed());
    }

    public function test_other_categories_keep_the_popular_order(): void
    {
        $ids = [$this->product('few', ['reviews' => 1])->id, $this->product('many', ['reviews' => 5])->id];
        EaCategory::where('slug', 'forex-ea-mt5')->first()->products()->attach($ids);
        $this->assertSame(['many', 'few'], $this->slugs('ea_category=forex-ea-mt5'));
    }

    public function test_a_resend_from_the_hub_keeps_the_best_seller_and_its_position(): void
    {
        config(['services.ea_store.internal_key' => 'k']);
        $p = $this->product('qa-ea', ['is_active' => false]);
        $this->category()->products()->attach($p, ['position' => 3]);

        $this->withToken('k')->postJson('/api/internal/products/sync', [
            'slug' => 'qa-ea', 'name' => 'QA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 4900, 'sale_price_cents' => 4900, 'ea_categories' => ['forex-ea-mt5'],
        ])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['best-selling', 'forex-ea-mt5'], $p->eaCategories()->pluck('slug')->all());
        $this->assertSame(3, (int) $this->category()->products()->first()->pivot->position);
    }
}
