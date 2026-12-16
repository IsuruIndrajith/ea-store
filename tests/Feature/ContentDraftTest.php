<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\EditProductDraft;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\SetReviewResource;
use App\Filament\Resources\SetReviewResource\Pages\EditSetReview;
use App\Filament\Resources\SetReviewResource\Pages\EditSetReviewDraft;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\Redirect;
use App\Models\SetReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class ContentDraftTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cd-key';

    private const EXT = 'ea-hub:ea:1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function admin(bool $admin = true): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => $admin])->save();
        $this->actingAs($u);

        return $u;
    }

    private function live(array $o = []): Product
    {
        return Product::create($o + [
            'slug' => 'cd-ea', 'external_id' => self::EXT, 'name' => 'CD', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'status' => 'published', 'sku' => 'T10EA-0001',
            'meta_title' => 'Live title', 'meta_description' => 'Live desc', 'extended' => ['description_md' => 'LIVE BODY'],
        ]);
    }

    private function psync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $o + [
            'external_id' => self::EXT, 'slug' => 'cd-ea', 'name' => 'CD', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'meta_title' => 'Gen title', 'meta_description' => 'Gen desc',
            'extended' => ['description_md' => 'GEN BODY'],
        ]);
    }

    private function review(array $o = []): SetReview
    {
        return SetReview::create($o + [
            'product_id' => $this->live()->id, 'product_slug' => 'cd-ea', 'external_id' => self::EXT, 'slug' => 'cd-settings', 'status' => 'published',
            'h1' => 'H1', 'meta_title' => 'MT', 'meta_description' => 'MD', 'content' => ['risk_disclaimer' => 'Risk.', 'final_verdict' => 'LIVE V'],
        ]);
    }

    private function rsync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/set-reviews/sync', $o + [
            'external_id' => self::EXT, 'product_slug' => 'cd-ea', 'slug' => 'hub-slug', 'h1' => 'Gen H1', 'meta_title' => 'Gen MT',
            'content' => ['final_verdict' => 'GEN V', 'risk_disclaimer' => 'Risk.', 'images' => [['url' => 'https://x/y.jpg']]],
        ]);
    }

    public function test_product_regenerate_on_published_keeps_live_and_creates_one_pending_draft(): void
    {
        $p = $this->live();
        $before = $p->fresh()->toArray();
        Log::spy();

        $this->psync(['status' => 'published', 'sku' => 'T10EA-0999'])->assertOk()->assertJsonPath('pending_draft', true);
        $this->psync(['meta_title' => 'Gen title 2'])->assertOk();

        $this->assertSame($before, $p->fresh()->toArray());
        $this->assertSame(1, ContentDraft::count());
        $d = ContentDraft::first();
        $this->assertSame('Gen title 2', $d->data['meta_title']);
        $this->assertSame('GEN BODY', $d->data['extended.description_md']);
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => $m === 'content draft received')->twice();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'ignored publish fields'))->once();
        $this->getJson('/api/products/cd-ea')->assertOk()->assertJsonPath('data.meta_title', 'Live title');
    }

    public function test_protected_fields_never_enter_a_draft(): void
    {
        $p = $this->live();
        $this->psync([
            'slug' => 'new-slug', 'thumbnail_url' => 'https://h/t.jpg', 'checkout_product_id' => '99', 'checkout_variation_id' => '98',
            'categories' => ['c'], 'ea_categories' => ['forex-ea-mt5'], 'currency_pairs' => ['xauusd'], 'sku_suggestion' => 'T10EA-0777',
            'extended' => ['description_md' => 'GEN', 'images' => [['url' => 'https://h/a.jpg']]],
        ])->assertOk();

        $d = ContentDraft::first();
        $this->assertSame('new-slug', $d->data['slug_suggestion']);
        $this->assertSame(['meta_title', 'meta_description', 'version', 'slug_suggestion', 'extended.description_md'], array_keys($d->data));
        $fresh = $p->fresh();
        $this->assertSame(['cd-ea', 'T10EA-0001', null, null, null], [$fresh->slug, $fresh->sku, $fresh->checkout_product_id, $fresh->checkout_variation_id, $fresh->thumbnail_url]);
        $this->assertSame(0, $fresh->eaCategories()->count() + $fresh->currencyPairs()->count() + $fresh->categories()->count());
    }

    public function test_draft_and_in_review_items_are_still_written_directly(): void
    {
        $p = $this->live(['status' => 'in_review']);
        $this->psync()->assertSuccessful()->assertJsonMissingPath('pending_draft');
        $this->assertSame('Gen title', $p->fresh()->meta_title);
        $this->assertSame(0, ContentDraft::count());
        $this->withToken('bad')->postJson('/api/internal/products/sync', [])->assertUnauthorized();
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', ['slug' => 'x'])->assertStatus(422);
    }

    public function test_second_regeneration_replaces_edited_fields_and_leaves_unsent_keys(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync()->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])
            ->fillForm(['meta_title' => 'My title'])->call('save');
        $d = ContentDraft::first();
        $d->saveFromForm(['thumbnail_url' => '/images/eas/cd-ea/mine.jpg']);

        $this->psync(['meta_title' => 'Gen title v3', 'meta_description' => 'Gen desc v3'])->assertOk();

        $d->refresh();
        $this->assertSame('Gen title v3', $d->data['meta_title']);
        $this->assertSame('Gen desc v3', $d->data['meta_description']);
        $this->assertSame('/images/eas/cd-ea/mine.jpg', $d->data['thumbnail_url']); // not sent by the hub: untouched
        $this->assertSame('Gen title v3', $d->generated['meta_title']);
        $this->assertSame(1, ContentDraft::count());
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->assertDontSee('Regenerated text available');
    }

    public function test_locked_and_edited_fields_both_take_the_new_hub_value_for_a_product(): void
    {
        $this->admin();
        $p = $this->live(['locked_fields' => ['meta_title']]);
        $this->psync()->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->fillForm(['meta_description' => 'Mine'])->call('save');

        $this->psync(['meta_title' => 'New T', 'meta_description' => 'New D'])->assertOk();

        $d = ContentDraft::first();
        $this->assertSame(['New T', 'New D'], [$d->data['meta_title'], $d->data['meta_description']]);
        $this->assertSame('Live title', $p->fresh()->meta_title);
    }

    public function test_locked_and_edited_fields_both_take_the_new_hub_value_for_a_set_review(): void
    {
        $this->admin();
        $r = $this->review(['locked_fields' => ['h1']]);
        $this->rsync()->assertOk();
        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])->fillForm(['meta_title' => 'Mine'])->call('save');

        $this->rsync(['h1' => 'New H1', 'meta_title' => 'New MT'])->assertOk();

        $d = ContentDraft::first();
        $this->assertSame(['New H1', 'New MT'], [$d->data['h1'], $d->data['meta_title']]);
    }

    public function test_slug_changes_live_only_when_the_editor_changed_the_suggestion(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync(['slug' => 'hub-new-slug'])->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->callAction('publish_draft');
        $this->assertSame('cd-ea', $p->fresh()->slug);
    }

    public function test_new_version_waits_in_the_draft_then_publishes_and_the_editor_field_saves_it(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync(['version' => 'v2'])->assertOk();
        $this->assertSame('v1', $p->fresh()->version);
        $this->assertSame('v2', ContentDraft::first()->data['version']);
        $this->getJson('/api/products/cd-ea')->assertJsonPath('data.version', 'v1');

        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->assertFormSet(['version' => 'v2'])->callAction('publish_draft');
        $this->assertSame('v2', $p->fresh()->version);
        $this->getJson('/api/products/cd-ea')->assertJsonPath('data.version', 'v2');

        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->fillForm(['version' => 'v3'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('v3', $p->fresh()->version);
    }

    public function test_edit_pages_have_no_release_action(): void
    {
        $this->admin();
        $r = $this->review(['locked_fields' => ['h1']]);
        $p = Product::first();
        $p->update(['locked_fields' => ['meta_title']]);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertActionDoesNotExist('release');
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertActionDoesNotExist('release');
    }

    public function test_publish_draft_updates_live_moves_updated_at_and_keeps_slug(): void
    {
        $this->admin();
        $p = $this->live();
        $p->forceFill(['updated_at' => '2020-01-01 00:00:00'])->saveQuietly();
        $this->psync(['slug' => 'other'])->assertOk();

        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->callAction('publish_draft');

        $f = $p->fresh();
        $this->assertSame(['Gen title', 'GEN BODY', 'cd-ea', 'published'], [$f->meta_title, $f->extended['description_md'], $f->slug, $f->status]);
        $this->assertTrue($f->updated_at->gt('2021-01-01'));
        $this->assertSame('published', ContentDraft::first()->status);
        $this->assertNull(ContentDraft::pendingFor($p));
    }

    public function test_publish_draft_with_edited_slug_goes_through_the_redirect_logic(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync()->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])
            ->fillForm(['slug' => 'cd-ea-v2'])->call('save')->callAction('publish_draft');

        $this->assertSame('cd-ea-v2', $p->fresh()->slug);
        $this->assertNotNull(Redirect::where('from_path', '/product/cd-ea')->first());
    }

    public function test_locked_field_is_published_like_any_other(): void
    {
        $this->admin();
        $p = $this->live(['locked_fields' => ['meta_title', 'meta_description']]);
        $this->psync()->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])
            ->fillForm(['meta_description' => 'Edited in draft'])->call('save')->callAction('publish_draft');

        $f = $p->fresh();
        $this->assertSame(['Gen title', 'Edited in draft'], [$f->meta_title, $f->meta_description]);
    }

    public function test_publish_gate_blocks_a_draft_with_empty_seo_fields_and_missing_sku(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync(['meta_title' => ''])->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->callAction('publish_draft')
            ->assertNotified('Cannot publish draft. Missing: SEO title.');
        $this->assertSame('Live title', $p->fresh()->meta_title);
        $this->assertSame('pending', ContentDraft::first()->status);

        $q = Product::create(['slug' => 'nosku', 'name' => 'N', 'version' => 'v', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'meta_title' => 'T', 'meta_description' => 'D']);
        config(['sku.required_for_publish' => true]);
        try {
            $q->transitionTo('published', $this->admin());
            $this->fail('gate');
        } catch (\DomainException $e) {
            $this->assertSame('Cannot publish. Missing: EA ID (SKU).', $e->getMessage());
        }
        $q->update(['meta_title' => '', 'slug' => ' ']);
        $this->expectExceptionMessage('SEO title, Slug, EA ID (SKU)');
        $q->fresh()->transitionTo('published', $this->admin());
    }

    public function test_discard_leaves_live_untouched_and_non_admin_cannot_use_the_draft(): void
    {
        $p = $this->live();
        $this->psync()->assertOk();
        $this->admin(false);
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->assertForbidden();

        $this->admin();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->callAction('discard_draft');
        $this->assertSame('discarded', ContentDraft::first()->status);
        $this->assertSame('Live title', $p->fresh()->meta_title);
    }

    public function test_list_badge_shows_new_draft_pending(): void
    {
        $this->admin();
        $p = $this->live();
        Livewire::test(ListProducts::class)->assertDontSee('New draft pending');
        $this->psync()->assertOk();
        Livewire::test(ListProducts::class)->assertSee('New draft pending');
    }

    public function test_set_review_regenerate_on_published_creates_draft_and_publishing_it_updates_live(): void
    {
        $this->admin();
        $r = $this->review();
        $before = $r->fresh()->toArray();

        $this->rsync()->assertOk()->assertJsonPath('pending_draft', true);
        $this->assertSame($before, $r->fresh()->toArray());
        $d = ContentDraft::first();
        $this->assertSame('hub-slug', $d->data['slug_suggestion']);
        $this->assertSame([['url' => 'https://x/y.jpg']], $d->data['content.images']);
        $this->getJson('/api/set-reviews/cd-settings')->assertOk();

        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])->callAction('publish_draft');
        $f = $r->fresh();
        $this->assertSame(['Gen H1', 'GEN V', 'cd-settings', 'published'], [$f->h1, $f->content['final_verdict'], $f->slug, $f->status]);
        $this->assertSame([['url' => 'https://x/y.jpg']], $f->content['images']);
    }

    public function test_set_review_gate_blocks_draft_without_risk_disclaimer(): void
    {
        $this->admin();
        $r = $this->review();
        $this->rsync(['content' => ['risk_disclaimer' => '']])->assertOk();
        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])->callAction('publish_draft')
            ->assertNotified('Cannot publish draft. Missing: Risk disclaimer.');
        $this->assertSame('Risk.', $r->fresh()->content['risk_disclaimer']);
    }

    public function test_set_review_editor_shows_and_saves_the_six_extra_keys(): void
    {
        $this->admin();
        $r = $this->review(['status' => 'draft', 'content' => ['risk_disclaimer' => 'R', 'specs_table' => [['parameter' => 'P', 'value' => 'V']], 'review_methodology' => 'How']]);
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->assertFormSet(['review_methodology' => 'How'])
            ->fillForm(['product_page_cta' => 'Buy', 'requirements_table' => '[{"requirement":"A","detail":"B"}]'])->call('save')->assertHasNoFormErrors();
        $c = $r->fresh()->content;
        $this->assertSame([['parameter' => 'P', 'value' => 'V']], $c['specs_table']);
        $this->assertSame(['Buy', [['requirement' => 'A', 'detail' => 'B']]], [$c['product_page_cta'], $c['requirements_table']]);
    }

    public function test_legacy_set_review_tab_links_to_the_set_review_editor(): void
    {
        $this->admin();
        $r = $this->review();
        Livewire::test(EditProduct::class, ['record' => $r->product_id])
            ->assertSee('Open the set review editor');
    }

    public function test_draft_form_is_the_live_form_with_all_sections_images_and_protected_fields_untouched(): void
    {
        $this->admin();
        $r = $this->review();
        $r->update(['thumbnail_url' => '/images/eas/cd-ea/set-review/t.jpg']);
        $this->rsync(['content' => ['final_verdict' => 'GEN V', 'risk_disclaimer' => 'Risk.', 'review_methodology' => 'GEN HOW', 'specs_table' => [['parameter' => 'P', 'value' => 'V']]]])->assertOk();
        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])
            ->assertFormSet(['review_methodology' => 'GEN HOW'])
            ->fillForm(['product_page_cta' => 'Draft CTA', 'review_methodology' => 'My how'])->call('save');
        $d = ContentDraft::first();
        $this->assertSame('Draft CTA', $d->data['content.product_page_cta']);
        $this->assertSame('My how', $d->data['content.review_methodology']);
        $this->assertSame('LIVE V', $r->fresh()->content['final_verdict']);

        $p = Product::first();
        $this->psync()->assertOk();
        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])
            ->assertFormFieldIsDisabled('sku')
            ->fillForm(['sku' => 'T10EA-0555'])->call('save');
        ContentDraft::pendingFor($p)->saveFromForm(['thumbnail_url' => '/images/eas/cd-ea/new.jpg']);
        $pd = ContentDraft::pendingFor($p);
        $this->assertArrayNotHasKey('sku', $pd->data);
        $this->assertSame('/images/eas/cd-ea/new.jpg', $pd->data['thumbnail_url']);
        $this->assertSame('T10EA-0001', $p->fresh()->sku);
        $this->assertNull($p->fresh()->thumbnail_url);
        $pd->publish();
        $this->assertSame('/images/eas/cd-ea/new.jpg', $p->fresh()->thumbnail_url);
    }

    public function test_pending_draft_is_discarded_when_the_live_row_leaves_published(): void
    {
        $p = $this->live();
        $this->psync()->assertOk();
        $this->assertNotNull(ContentDraft::pendingFor($p));
        $p->transitionTo('draft', $this->admin());
        $this->assertNull(ContentDraft::pendingFor($p));
        $this->assertSame('discarded', ContentDraft::first()->status);
    }

    public function test_untouched_product_draft_publishes_all_regenerated_text_and_flags_nothing(): void
    {
        $this->admin();
        $p = $this->live(['short_description' => 'LIVE SHORT', 'extended' => [
            'description_md' => 'LIVE BODY', 'short_description' => 'LIVE SHORT', 'faqs' => [['q' => 'old', 'a' => 'old']], 'telegram_support_line' => 'LIVE TG',
        ]]);
        $this->psync(['extended' => [
            'description_md' => 'GEN BODY', 'short_description' => 'GEN SHORT', 'faqs' => [['q' => 'new', 'a' => 'new']], 'telegram_support_line' => 'GEN TG',
        ]])->assertOk();

        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->callAction('publish_draft');

        $f = $p->fresh();
        $this->assertSame(['GEN SHORT', 'GEN SHORT', [['q' => 'new', 'a' => 'new']], 'GEN TG', 'GEN BODY'],
            [$f->short_description, $f->extended['short_description'], $f->extended['faqs'], $f->extended['telegram_support_line'], $f->extended['description_md']]);
    }

    public function test_locked_field_shows_the_new_hub_value_in_the_draft(): void
    {
        $this->admin();
        $p = $this->live(['locked_fields' => ['meta_description']]);
        $this->psync()->assertOk();
        $d = ContentDraft::first();
        $this->assertSame(['Gen title', 'Gen desc'], [$d->data['meta_title'], $d->data['meta_description']]);

        Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->assertFormSet(['meta_description' => 'Gen desc'])->callAction('publish_draft');
        $this->assertSame(['Gen title', 'Gen desc'], [$p->fresh()->meta_title, $p->fresh()->meta_description]);
    }

    public function test_set_review_slug_is_disabled_in_the_draft_once_live(): void
    {
        $this->admin();
        $r = $this->review(['published_at' => now()]);
        $this->rsync()->assertOk();
        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])->assertFormFieldIsDisabled('slug');
    }

    public function test_product_draft_form_has_no_editable_field_that_publish_would_drop(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync()->assertOk();
        $names = collect(Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()])->instance()->getForm('form')->getFlatFields())->keys();
        $allowed = ['slug', 'sku', 'version', 'meta_title', 'meta_description', 'robots', 'og_image', 'short_description', 'description_md', 'thumbnail_file', 'gallery_images', 'currency_pair_ids'];
        $stray = $names->reject(fn ($n) => in_array($n, $allowed, true) || str_starts_with($n, 'ea_cat_groups') || str_starts_with($n, 'gallery_images'));
        $this->assertSame([], $stray->values()->all());
    }

    public function test_locked_extended_short_description_is_published(): void
    {
        $this->admin();
        $p = $this->live(['locked_fields' => ['short_description'], 'extended' => ['short_description' => 'LIVE SHORT', 'description_md' => 'B']]);
        $d = ContentDraft::create(['draftable_type' => $p->getMorphClass(), 'draftable_id' => $p->id, 'status' => 'pending', 'generated' => [], 'data' => ['extended.short_description' => 'GEN SHORT']]);
        $d->publish();
        $this->assertSame('GEN SHORT', $p->fresh()->extended['short_description']);
    }

    public function test_a_non_admin_calling_publish_or_discard_directly_is_refused(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync()->assertOk();
        $t = Livewire::test(EditProductDraft::class, ['record' => $p->getRouteKey()]);
        $this->admin(false);
        $t->assertActionHidden('publish_draft')->call('mountAction', 'publish_draft')->call('callMountedAction');
        $t->assertActionHidden('discard_draft')->call('mountAction', 'discard_draft')->call('callMountedAction');
        $this->assertSame('pending', ContentDraft::first()->status);
        $this->assertSame('Live title', $p->fresh()->meta_title);
    }

    public function test_migration_down_and_up_work(): void
    {
        $path = 'database/migrations/2026_12_08_100000_create_content_drafts_table.php';
        $this->assertTrue(Schema::hasTable('content_drafts'));
        Artisan::call('migrate:rollback', ['--path' => $path]);
        $this->assertFalse(Schema::hasTable('content_drafts'));
        Artisan::call('migrate', ['--path' => $path]);
        $this->assertTrue(Schema::hasTable('content_drafts'));
    }

    public function test_product_edit_page_shows_a_draft_waiting_banner_linking_to_the_draft(): void
    {
        $this->admin();
        $p = $this->live();
        $this->psync()->assertOk();
        ContentDraft::query()->update(['created_at' => '2026-12-10 20:00:00']); // UTC; Colombo is +5:30, so the next day

        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])
            ->assertSee('New ea-hub content is waiting in a draft')
            ->assertSee('received 2026-12-11 01:30 Asia/Colombo, UTC+5:30')
            ->assertSee(ProductResource::getUrl('draft', ['record' => $p]), false);
    }

    public function test_set_review_edit_page_shows_a_draft_waiting_banner_linking_to_the_draft(): void
    {
        $this->admin();
        $r = $this->review();
        $this->rsync()->assertOk();

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->assertSee('New ea-hub content is waiting in a draft')
            ->assertSee(SetReviewResource::getUrl('draft', ['record' => $r]), false);
    }

    public function test_no_banner_without_a_pending_draft_or_when_the_draft_is_not_pending(): void
    {
        $this->admin();
        $r = $this->review();
        $p = Product::first();
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertDontSee('waiting in a draft');
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertDontSee('waiting in a draft');

        $this->psync()->assertOk();
        $this->rsync()->assertOk();
        ContentDraft::query()->update(['status' => 'discarded']);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->assertDontSee('waiting in a draft');
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertDontSee('waiting in a draft');
    }

    public function test_label_text_about_ea_hub_not_overwriting_is_gone(): void
    {
        foreach ([app_path(), resource_path()] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $this->assertStringNotContainsString('will not overwrite', file_get_contents($f->getPathname()), $f->getPathname());
            }
        }
    }
}
