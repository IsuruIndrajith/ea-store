<?php

namespace Tests\Feature;

use App\Filament\Resources\SetReviewResource\Pages\EditSetReview;
use App\Filament\Resources\SetReviewResource\Pages\ListSetReviews;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

/** Set review draft workflow. Data: rows created in each test (seeded, not production data). */
class SetReviewWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'srw-key';

    private const EXT = 'ea-hub:ea:7';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY]);
    }

    private function user(bool $admin = true): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => $admin])->save();

        return $u;
    }

    private function product(array $o = []): Product
    {
        return Product::firstWhere('slug', $o['slug'] ?? 'srw-ea') ?? Product::create($o + [
            'slug' => 'srw-ea', 'external_id' => self::EXT, 'name' => 'SRW', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'status' => 'published', 'meta_title' => 'T', 'meta_description' => 'D',
        ]);
    }

    private function review(array $o = []): SetReview
    {
        return SetReview::create($o + [
            'product_id' => $this->product()->id, 'product_slug' => 'srw-ea', 'slug' => 'srw-settings', 'status' => 'draft',
            'h1' => 'H1', 'meta_title' => 'MT', 'meta_description' => 'MD', 'content' => ['risk_disclaimer' => 'Risk.', 'final_verdict' => 'V'],
        ]);
    }

    private function sync(array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/set-reviews/sync', $o + [
            'external_id' => self::EXT, 'product_slug' => 'srw-ea', 'h1' => 'Hub H1', 'meta_title' => 'Hub MT', 'content' => ['final_verdict' => 'Hub V'],
        ]);
    }

    // ─── Migration (AC1-2) ───────────────────────────────────────────────────

    public function test_draft_set_review_keeps_editor_content_images_and_takes_hub_when_none(): void
    {
        $r = $this->review(['content' => ['final_verdict' => 'V', 'images' => [['url' => '/images/eas/x.jpg']]]]);
        $this->sync(['content' => ['final_verdict' => 'Hub V', 'images' => [['url' => '/images/eas/hub.jpg']]]])->assertSuccessful();
        $c = $r->fresh()->content;
        $this->assertSame('Hub V', $c['final_verdict']);
        $this->assertSame('/images/eas/x.jpg', $c['images'][0]['url']);

        $r->update(['content' => ['final_verdict' => 'V']]);
        $this->sync(['content' => ['images' => [['url' => '/images/eas/hub.jpg']]]])->assertSuccessful();
        $this->assertSame('/images/eas/hub.jpg', $r->fresh()->content['images'][0]['url']);
    }

    public function test_ac2_migration_backfills_status_and_keeps_urls_and_links(): void
    {
        $path = 'database/migrations/2026_12_07_100000_add_workflow_columns_to_set_reviews.php';
        Artisan::call('migrate:rollback', ['--path' => $path]);
        $this->assertFalse(\Schema::hasColumn('set_reviews', 'status'));
        $at = '2026-01-02 03:04:05';
        DB::table('set_reviews')->insert([
            ['slug' => 'live', 'product_slug' => 'p1', 'product_id' => null, 'is_published' => 1, 'created_at' => $at],
            ['slug' => 'off', 'product_slug' => 'p2', 'product_id' => null, 'is_published' => 0, 'created_at' => $at],
        ]);

        Artisan::call('migrate', ['--path' => $path]);

        $live = DB::table('set_reviews')->where('slug', 'live')->first();
        $off = DB::table('set_reviews')->where('slug', 'off')->first();
        $this->assertSame(['published', 1, $at, 'p1', null], [$live->status, (int) $live->is_published, $live->published_at, $live->product_slug, $live->product_id]);
        $this->assertSame(['draft', 0, null], [$off->status, (int) $off->is_published, $off->published_at]);
        foreach (['status', 'published_at', 'external_id', 'locked_fields'] as $c) {
            $this->assertTrue(\Schema::hasColumn('set_reviews', $c));
        }
        $this->assertSame('draft', DB::table('set_reviews')->insertGetId(['slug' => 'x', 'product_slug' => 'x']) ? DB::table('set_reviews')->where('slug', 'x')->value('status') : null);
    }

    public function test_link_published_orphans_command_dry_run_then_real_and_generic(): void
    {
        $p = $this->product(['slug' => 'btx']);
        $orphan = SetReview::create(['slug' => 'o', 'product_slug' => 'btx', 'status' => 'published']);
        $other = SetReview::create(['slug' => 'n', 'product_slug' => 'no-such-product', 'status' => 'published']);
        $linked = SetReview::create(['slug' => 'l', 'product_id' => $this->product(['slug' => 'other-ea', 'external_id' => 'e9'])->id, 'product_slug' => 'other-ea', 'status' => 'published']);

        Artisan::call('set-reviews:link-published-orphans', ['--dry-run' => true]);
        $this->assertSame(['published', null], [$orphan->fresh()->status, $orphan->fresh()->product_id]);

        Artisan::call('set-reviews:link-published-orphans');
        $this->assertSame(['draft', false, $p->id], [$orphan->fresh()->status, $orphan->fresh()->is_published, $orphan->fresh()->product_id]);
        $this->assertSame('published', $other->fresh()->status);
        $this->assertSame('published', $linked->fresh()->status);
    }

    // ─── Model (AC3-5, 9) ────────────────────────────────────────────────────

    public function test_ac3_is_published_follows_status_and_direct_writes_are_ignored(): void
    {
        $r = $this->review();
        $r->update(['is_published' => true]);
        $this->assertFalse($r->fresh()->is_published);

        $r->update(['status' => 'published']);
        $this->assertTrue($r->fresh()->is_published);
        $this->assertNotNull($r->fresh()->published_at);

        $r->update(['is_published' => false]);
        $this->assertTrue($r->fresh()->is_published);
    }

    public function test_ac4_transitions_admin_only_and_draft_cannot_jump(): void
    {
        $r = $this->review();
        $admin = $this->user();
        $r->transitionTo('published', $admin);
        $this->assertTrue($r->fresh()->is_published);
        $r->transitionTo('draft', $admin);
        $this->assertFalse($r->fresh()->is_published);

        try {
            $r->transitionTo('in_review', $admin);
            $this->fail('in_review is no longer a target');
        } catch (\DomainException) {
        }

        $this->expectException(AuthorizationException::class);
        $r->transitionTo('published', $this->user(false));
    }

    public function test_ac5_publish_gate_order_and_message(): void
    {
        $admin = $this->user();
        $r = SetReview::create(['slug' => ' ', 'product_slug' => 'x', 'status' => 'in_review', 'meta_title' => '  ']);
        $this->assertSame(['SEO title', 'Meta description', 'Slug', 'Page heading (H1)', 'Linked product', 'Risk disclaimer'], $r->missingForPublish());
        try {
            $r->transitionTo('published', $admin);
            $this->fail('blocked');
        } catch (\DomainException $e) {
            $this->assertSame('Cannot publish. Missing: SEO title, Meta description, Slug, Page heading (H1), Linked product, Risk disclaimer.', $e->getMessage());
        }
        $this->assertSame('in_review', $r->fresh()->status);
    }

    public function test_gate1_linked_product_must_be_published(): void
    {
        $r = $this->review(['status' => 'in_review']);
        $r->product->update(['status' => 'draft']);
        $this->assertSame(['Linked product not published'], $r->fresh()->missingForPublish());
        $this->expectExceptionMessage('Cannot publish. Missing: Linked product not published.');
        $r->transitionTo('published', $this->user());
    }

    public function test_gate1_risk_disclaimer_is_required(): void
    {
        $r = $this->review(['status' => 'in_review', 'content' => ['risk_disclaimer' => '  ']]);
        $this->assertSame(['Risk disclaimer'], $r->missingForPublish());
    }

    public function test_ac9_only_published_is_public(): void
    {
        $r = $this->review();
        foreach (['draft', 'in_review'] as $st) {
            $r->update(['status' => $st]);
            $this->getJson('/api/set-reviews/srw-settings')->assertNotFound();
            $this->assertSame([], $this->getJson('/api/set-reviews')->json('data'));
            $this->assertStringNotContainsString('srw-settings', $this->getJson('/api/sitemap')->getContent());
            $this->assertNull($this->getJson('/api/products/srw-ea')->json('data.set_review_slug'));
            $this->assertNull($this->getJson('/api/products/srw-ea')->json('data.set_review_data')); // B1: no content leak
        }
        $r->update(['status' => 'published']);
        $this->getJson('/api/set-reviews/srw-settings')->assertOk()->assertJsonPath('data.is_published', true);
        $this->assertCount(1, $this->getJson('/api/set-reviews')->json('data'));
        $this->assertStringContainsString('srw-settings', $this->getJson('/api/sitemap')->getContent());
        $this->assertSame('srw-settings', $this->getJson('/api/products/srw-ea')->json('data.set_review_slug'));
        $this->assertSame('V', $this->getJson('/api/products/srw-ea')->json('data.set_review_data.final_verdict'));
    }

    // ─── Auto-unpublish (GATE 1) ─────────────────────────────────────────────

    public function test_unpublishing_a_product_moves_its_set_review_to_draft(): void
    {
        $r = $this->review(['status' => 'published']);
        $admin = $this->user();

        $r->product->transitionTo('draft', $admin);

        $this->assertSame(['draft', false], [$r->fresh()->status, $r->fresh()->is_published]);
        $this->getJson('/api/set-reviews/srw-settings')->assertNotFound();
    }

    public function test_product_unpublish_also_takes_in_review_set_review_to_draft_but_leaves_a_draft_alone(): void
    {
        $r = $this->review(['status' => 'in_review']);
        $r->product->transitionTo('draft', $this->user());
        $this->assertSame('draft', $r->fresh()->status);

        $r2 = $this->review(['status' => 'in_review', 'slug' => 'two', 'product_id' => $this->product(['slug' => 'ea2', 'external_id' => 'e2'])->id]);
        $r2->product->update(['meta_title' => 'changed']); // product stays published
        $this->assertSame('in_review', $r2->fresh()->status);
    }

    // ─── Sync (AC10-15) ──────────────────────────────────────────────────────

    public function test_ac10_unknown_product_is_422_and_nothing_is_written(): void
    {
        $this->sync()->assertStatus(422)->assertExactJson(['message' => 'Product not found in Top10EA. Send the product page first.']);
        $this->assertSame(0, SetReview::count());
        $this->sync(['external_id' => null])->assertStatus(422)->assertJsonValidationErrors(['external_id']);
    }

    public function test_ac10_product_is_not_found_by_slug(): void
    {
        $this->product(['external_id' => 'other']);
        $this->sync()->assertStatus(422);
        $this->assertSame(0, SetReview::count());
    }

    public function test_ac12_ac13_new_row_is_a_linked_draft_and_publish_keys_are_ignored_and_logged(): void
    {
        $p = $this->product(['slug' => 'store-slug']);
        Log::shouldReceive('warning')->once()->with('set review sync: ignored publish fields', \Mockery::on(
            fn ($c) => $c['external_id'] === self::EXT && $c['keys'] === ['is_published', 'status']
        ));

        $this->sync(['is_published' => true, 'status' => 'published'])
            ->assertSuccessful()->assertJsonPath('ignored_fields', ['is_published', 'status']);

        $this->assertDatabaseHas('set_reviews', [
            'external_id' => self::EXT, 'status' => 'draft', 'is_published' => false, 'product_id' => $p->id, 'product_slug' => 'store-slug',
        ]);
    }

    public function test_ac11_matches_by_external_id_then_product_then_legacy_slug(): void
    {
        $p = $this->product();
        $byProduct = SetReview::create(['slug' => 'a', 'product_id' => $p->id, 'product_slug' => 'srw-ea']);
        $this->sync()->assertSuccessful();
        $this->assertSame([1, self::EXT], [SetReview::count(), $byProduct->fresh()->external_id]);

        $byProduct->delete();
        $legacy = SetReview::create(['slug' => 'b', 'product_slug' => 'srw-ea']);
        $this->sync()->assertSuccessful();
        $this->assertSame([1, self::EXT, $p->id], [SetReview::count(), $legacy->fresh()->external_id, $legacy->fresh()->product_id]);
    }

    public function test_ac11_product_review_owned_by_another_external_id_is_422(): void
    {
        $p = $this->product();
        SetReview::create(['slug' => 'a', 'product_id' => $p->id, 'product_slug' => 'srw-ea', 'external_id' => 'ea-hub:ea:99', 'h1' => 'keep']);
        $this->sync()->assertStatus(422);
        $this->assertSame('keep', SetReview::first()->h1);
    }

    public function test_ac14_draft_resend_takes_hub_values_even_when_locked_fields_is_set(): void
    {
        $r = $this->review(['external_id' => self::EXT, 'locked_fields' => ['h1', 'content.final_verdict']]);

        $this->sync(['slug' => 'hub-new-slug', 'h1' => 'Hub H1', 'meta_description' => 'Hub MD', 'content' => ['final_verdict' => 'Hub V', 'seo_introduction' => 'Intro']])
            ->assertSuccessful()->assertJsonPath('skipped_locked', ['slug']);

        $r = $r->fresh();
        $this->assertSame(['Hub H1', 'Hub MT', 'Hub MD', 'srw-settings', 'draft'], [$r->h1, $r->meta_title, $r->meta_description, $r->slug, $r->status]);
        $this->assertEquals(['final_verdict' => 'Hub V', 'seo_introduction' => 'Intro'], $r->content);
    }

    public function test_ac14_draft_resend_relinks_product(): void
    {
        $r = $this->review(['external_id' => self::EXT, 'product_id' => null, 'product_slug' => 'old']);
        $this->sync()->assertSuccessful();
        $this->assertSame(Product::first()->id, $r->fresh()->product_id);
        $this->assertSame('srw-ea', $r->fresh()->product_slug);
    }

    public function test_ac15_published_is_not_touched_and_gets_a_pending_draft(): void
    {
        $r = $this->review(['status' => 'published']);
        $before = $r->fresh()->getAttributes();

        $this->sync()->assertOk()->assertJsonPath('pending_draft', true);
        $this->assertNotNull(ContentDraft::pendingFor($r));

        $after = $r->fresh()->getAttributes();
        $this->assertSame(self::EXT, $after['external_id']); // only the null identity link is claimed
        $this->assertSame($before, array_merge($after, ['external_id' => null, 'updated_at' => $before['updated_at']]));
    }

    // ─── Orphan linking (DIAGNOSIS fix 2) ────────────────────────────────────

    public function test_orphan_set_review_is_attached_when_its_product_arrives(): void
    {
        $orphan = SetReview::create(['slug' => 'o', 'product_slug' => 'hub-slug', 'external_id' => self::EXT]);
        $legacy = SetReview::create(['slug' => 'l', 'product_slug' => 'other-hub-slug']);

        $post = fn (string $slug, string $ext) => $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'external_id' => $ext, 'slug' => $slug, 'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1,
        ])->assertSuccessful();

        $post('hub-slug', self::EXT);
        $p = Product::where('external_id', self::EXT)->first();
        $this->assertSame([$p->id, 'hub-slug'], [$orphan->fresh()->product_id, $orphan->fresh()->product_slug]);

        $post('other-hub-slug', 'ea-hub:ea:8'); // by hub slug
        $this->assertSame(Product::where('external_id', 'ea-hub:ea:8')->value('id'), $legacy->fresh()->product_id);
    }

    public function test_orphan_is_attached_even_when_the_product_is_frozen_and_never_steals_a_linked_review(): void
    {
        $p = $this->product(['slug' => 'live-ea']);
        $orphan = SetReview::create(['slug' => 'o', 'product_slug' => 'live-ea', 'external_id' => self::EXT]);
        $body = ['external_id' => self::EXT, 'slug' => 'live-ea', 'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1];

        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $body)->assertSuccessful()->assertJsonPath('pending_draft', true);
        $this->assertSame($p->id, $orphan->fresh()->product_id);

        $second = SetReview::create(['slug' => 'o2', 'product_slug' => 'live-ea']);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $body)->assertSuccessful();
        $this->assertNull($second->fresh()->product_id); // the product already has a set review
    }

    // ─── Filament (AC4-8) ────────────────────────────────────────────────────

    public function test_ac4_actions_follow_status_and_are_admin_only(): void
    {
        $r = $this->review();
        $this->actingAs($this->user());
        $page = fn () => Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()]);

        $page()->assertActionVisible('publish')->assertActionHidden('unpublish')->callAction('publish');
        $this->assertSame('published', $r->fresh()->status);
        $page()->assertActionVisible('unpublish')->callAction('unpublish');
        $this->assertSame('draft', $r->fresh()->status);

        $this->actingAs($this->user(false));
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertForbidden();
    }

    public function test_ac5_publish_action_saves_form_and_shows_exact_message(): void
    {
        $r = $this->review(['status' => 'in_review']);
        $this->actingAs($this->user());

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->fillForm(['meta_description' => '', 'h1' => 'Edited H1'])
            ->callAction('publish')
            ->assertNotified('Cannot publish. Missing: Meta description.');

        $this->assertSame(['in_review', 'Edited H1'], [$r->fresh()->status, $r->fresh()->h1]);
    }

    public function test_ac6_no_published_toggle_slug_locks_after_publish_and_counters_show(): void
    {
        $r = $this->review();
        $this->actingAs($this->user());
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->assertFormFieldDoesNotExist('is_published')
            ->assertFormFieldIsEnabled('slug')
            ->assertSee('2 / 60')
            ->assertSee('2 / 160');

        $r->update(['status' => 'published']);
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertFormFieldIsDisabled('slug');
    }

    public function test_ac7_list_has_status_column_and_filter(): void
    {
        $d = $this->review();
        $pub = $this->review(['slug' => 'pub', 'status' => 'published']);
        $this->actingAs($this->user());
        Livewire::test(ListSetReviews::class)
            ->assertTableColumnExists('status')
            ->assertTableColumnDoesNotExist('is_published')
            ->assertTableColumnFormattedStateSet('slug', '/setting-reviews/pub', $pub)
            ->filterTable('status', 'published')
            ->assertCanSeeTableRecords([$pub])->assertCanNotSeeTableRecords([$d]);
    }

    public function test_ac8_edit_page_sets_no_lock_and_there_is_no_release_action(): void
    {
        $r = $this->review();
        $this->actingAs($this->user());

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->fillForm(['h1' => 'New H1', 'final_verdict' => 'New verdict'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertNull($r->fresh()->locked_fields);

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->assertDontSee('data-testid="locked-indicator"', false)
            ->assertActionDoesNotExist('release');
    }

    public function test_ac8_saving_without_changes_locks_nothing(): void
    {
        $r = $this->review();
        $this->actingAs($this->user());
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertNull($r->fresh()->locked_fields);
    }

    public function test_m1_hub_shaped_content_saved_unchanged_locks_nothing(): void
    {
        $r = $this->review(['content' => [
            'risk_disclaimer' => 'Risk.', 'who_should_use' => ['a', 'b'], 'final_verdict' => 'V',
            'set_files' => [['name' => 'a.set', 'body_md' => null]], 'faqs' => [['question' => 'Q', 'answer' => 'A']],
            'load_set_steps' => [['platform' => 'MT5', 'steps' => 'Open it']],
        ]]);
        $this->actingAs($this->user());
        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertNull($r->fresh()->locked_fields);
    }

    public function test_m1_orphan_slug_match_never_takes_a_review_owned_by_another_external_id(): void
    {
        $owned = SetReview::create(['slug' => 'o', 'product_slug' => 'hub-slug', 'external_id' => 'ea-hub:ea:99']);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'external_id' => self::EXT, 'slug' => 'hub-slug', 'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1,
        ])->assertSuccessful();
        $this->assertNull($owned->fresh()->product_id);
    }

    public function test_m2_command_skips_products_with_a_review_and_orphans_owned_by_another_ea(): void
    {
        $p = $this->product(['slug' => 'has-one']);
        SetReview::create(['slug' => 'l', 'product_id' => $p->id, 'product_slug' => 'has-one', 'status' => 'draft']);
        $second = SetReview::create(['slug' => 's', 'product_slug' => 'has-one', 'status' => 'published']);
        $p2 = $this->product(['slug' => 'other', 'external_id' => 'ea-hub:ea:2']);
        $foreign = SetReview::create(['slug' => 'f', 'product_slug' => 'other', 'external_id' => 'ea-hub:ea:99', 'status' => 'published']);

        Artisan::call('set-reviews:link-published-orphans');

        $this->assertSame(['published', null], [$second->fresh()->status, $second->fresh()->product_id]);
        $this->assertSame(['published', null], [$foreign->fresh()->status, $foreign->fresh()->product_id]);
    }

    public function test_m3_auto_unpublish_also_covers_a_review_joined_by_slug_only(): void
    {
        $p = $this->product();
        $slugOnly = SetReview::create(['slug' => 'so', 'product_slug' => 'srw-ea', 'status' => 'published']);
        $p->transitionTo('draft', $this->user());
        $this->assertSame(['draft', false], [$slugOnly->fresh()->status, $slugOnly->fresh()->is_published]);
    }

    public function test_m4_command_clears_published_at_of_a_linked_orphan_and_keeps_live_rows(): void
    {
        $p = $this->product(['slug' => 'btx']);
        $orphan = SetReview::create(['slug' => 'o', 'product_slug' => 'btx', 'status' => 'published']);
        $live = SetReview::create(['slug' => 'l', 'product_id' => $this->product(['slug' => 'live', 'external_id' => 'e3'])->id, 'product_slug' => 'live', 'status' => 'published']);
        $this->assertNotNull($orphan->fresh()->published_at);

        Artisan::call('set-reviews:link-published-orphans');

        $this->assertSame(['draft', null, $p->id], [$orphan->fresh()->status, $orphan->fresh()->published_at, $orphan->fresh()->product_id]);
        $this->assertNotNull($live->fresh()->published_at);
    }

    public function test_m7_product_sync_linking_a_published_orphan_moves_it_to_draft(): void
    {
        $orphan = SetReview::create(['slug' => 'o', 'product_slug' => 'hub-slug', 'external_id' => self::EXT, 'status' => 'published']);
        $this->withToken(self::KEY)->postJson('/api/internal/products/sync', [
            'external_id' => self::EXT, 'slug' => 'hub-slug', 'name' => 'N', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1,
        ])->assertSuccessful();

        $o = $orphan->fresh();
        $this->assertSame(['draft', false, null], [$o->status, $o->is_published, $o->published_at]);
        $this->assertNotNull($o->product_id);
        $this->getJson('/api/set-reviews/o')->assertNotFound();
    }
}
