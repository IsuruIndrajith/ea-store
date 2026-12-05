<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Contract tests for stages 6.8–6.10 from TEST_PLAN.md.
 * Tests POST /api/internal/set-reviews/sync and GET /api/set-reviews/{slug}.
 */
class SetReviewContractTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_KEY = 'test-internal-key-set-review';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::INTERNAL_KEY]);
        putenv('INTERNAL_API_KEY='.self::INTERNAL_KEY);
        $_ENV['INTERNAL_API_KEY'] = self::INTERNAL_KEY;
        $_SERVER['INTERNAL_API_KEY'] = self::INTERNAL_KEY;
    }

    protected function tearDown(): void
    {
        putenv('INTERNAL_API_KEY');
        unset($_ENV['INTERNAL_API_KEY'], $_SERVER['INTERNAL_API_KEY']);
        parent::tearDown();
    }

    private function product(string $slug, string $ext = 'ea-hub:ea:1'): Product
    {
        return Product::create([
            'slug' => $slug, 'external_id' => $ext, 'name' => $slug, 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1,
        ]);
    }

    private function sync(array $o)
    {
        return $this->withToken(self::INTERNAL_KEY)->postJson('/api/internal/set-reviews/sync', $o);
    }

    // ─── Stage 6.8: POST /api/internal/set-reviews/sync upserts ─────────────

    public function test_set_review_sync_with_valid_token_upserts_record(): void
    {
        $p = $this->product('test-ea-v10');

        $this->sync(['product_slug' => 'test-ea-v10', 'external_id' => 'ea-hub:ea:1', 'meta_title' => 'Test EA Settings Guide'])
            ->assertSuccessful()
            ->assertJsonPath('data.slug', 'test-ea-v10-settings-guide');
        $this->assertDatabaseHas('set_reviews', ['product_slug' => 'test-ea-v10', 'product_id' => $p->id, 'status' => 'draft', 'is_published' => false]);
    }

    public function test_set_review_sync_ignores_is_published_and_keeps_the_live_value(): void
    {
        $this->product('live-ea');
        Log::shouldReceive('warning')->once()->with('set review sync: ignored publish fields', \Mockery::on(
            fn ($c) => $c['keys'] === ['is_published'] && $c['external_id'] === 'ea-hub:ea:1'
        ));

        $this->sync(['product_slug' => 'live-ea', 'external_id' => 'ea-hub:ea:1', 'meta_title' => 'T', 'is_published' => true])
            ->assertSuccessful()->assertJsonPath('ignored_fields', ['is_published']);
        $this->assertDatabaseHas('set_reviews', ['product_slug' => 'live-ea', 'is_published' => false, 'status' => 'draft']);
    }

    public function test_set_review_sync_into_a_published_one_changes_nothing_and_the_live_url_stays_up(): void
    {
        $p = $this->product('live-ea');
        SetReview::create(['product_id' => $p->id, 'product_slug' => 'live-ea', 'slug' => 'live-settings', 'status' => 'published', 'h1' => 'Old', 'content' => ['a' => 1]]);
        $before = SetReview::first()->toArray();
        Log::shouldReceive('info')->once()->with('set review sync: re-import skipped, set review is not a draft', \Mockery::type('array'));

        $this->sync(['product_slug' => 'live-ea', 'external_id' => 'ea-hub:ea:1', 'slug' => 'new-slug', 'h1' => 'New', 'meta_title' => 'T2', 'content' => ['a' => 2]])
            ->assertSuccessful()->assertJsonPath('frozen', true);

        $after = SetReview::first()->toArray();
        $this->assertSame('ea-hub:ea:1', $after['external_id']); // the only change: the identity link is claimed
        $this->assertSame($before, array_merge($after, ['external_id' => null, 'updated_at' => $before['updated_at']]));
        $this->getJson('/api/set-reviews/live-settings')->assertOk();
        $this->getJson('/api/set-reviews/new-slug')->assertNotFound();
    }

    public function test_set_review_sync_into_a_draft_still_updates(): void
    {
        $p = $this->product('d-ea');
        SetReview::create(['product_id' => $p->id, 'product_slug' => 'd-ea', 'slug' => 'd-old', 'status' => 'draft']);
        $this->sync(['product_slug' => 'd-ea', 'external_id' => 'ea-hub:ea:1', 'slug' => 'd-new', 'meta_title' => 'T2'])
            ->assertSuccessful()->assertJsonMissingPath('frozen');
        // slug is store-owned after create
        $this->assertDatabaseHas('set_reviews', ['product_slug' => 'd-ea', 'slug' => 'd-old', 'meta_title' => 'T2', 'status' => 'draft']);
    }

    public function test_set_review_sync_missing_product_slug_returns_422(): void
    {
        $this->withToken(self::INTERNAL_KEY)
            ->postJson('/api/internal/set-reviews/sync', [
                'is_published' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['product_slug', 'external_id']);
    }

    public function test_set_review_sync_without_token_returns_401(): void
    {
        $this->postJson('/api/internal/set-reviews/sync', [
            'product_slug' => 'test-ea-v10',
        ])
            ->assertStatus(401);
    }

    public function test_set_review_sync_idempotent_on_reimport(): void
    {
        $this->product('gold-ea-v10');
        $payload = ['product_slug' => 'gold-ea-v10', 'external_id' => 'ea-hub:ea:1', 'meta_title' => 'First'];

        $this->sync($payload)->assertSuccessful();
        $payload['meta_title'] = 'Second';
        $this->sync($payload)->assertSuccessful();

        $this->assertSame(1, SetReview::where('product_slug', 'gold-ea-v10')->count());
        $this->assertSame('Second', SetReview::where('product_slug', 'gold-ea-v10')->value('meta_title'));
    }

    // ─── Stage 6.9: GET /api/set-reviews/{slug} unpublished → 404 ───────────

    public function test_get_set_review_returns_404_for_unpublished_without_token(): void
    {
        SetReview::create([
            'product_slug' => 'draft-ea-v10',
            'slug' => 'draft-ea-v10-settings-guide',
            'is_published' => false,
        ]);

        $this->getJson('/api/set-reviews/draft-ea-v10-settings-guide')
            ->assertStatus(404);
    }

    // ─── Stage 6.10: GET /api/set-reviews/{slug} with X-Internal-Key → 200 ──

    public function test_get_set_review_returns_200_with_internal_key_header(): void
    {
        SetReview::create([
            'product_slug' => 'draft-ea-v10',
            'slug' => 'draft-ea-v10-settings-guide',
            'is_published' => false,
            'meta_title' => 'Draft EA Settings Guide',
        ]);

        $this->withHeaders(['X-Internal-Key' => self::INTERNAL_KEY])
            ->getJson('/api/set-reviews/draft-ea-v10-settings-guide')
            ->assertOk()
            ->assertJsonPath('data.slug', 'draft-ea-v10-settings-guide');
    }

    public function test_get_set_review_returns_200_for_published_without_key(): void
    {
        SetReview::create([
            'product_slug' => 'live-ea-v10',
            'slug' => 'live-ea-v10-settings-guide',
            'is_published' => true,
        ]);

        $this->getJson('/api/set-reviews/live-ea-v10-settings-guide')
            ->assertOk()
            ->assertJsonPath('data.slug', 'live-ea-v10-settings-guide');
    }
}
