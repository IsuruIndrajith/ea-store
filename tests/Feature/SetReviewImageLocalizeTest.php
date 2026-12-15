<?php

namespace Tests\Feature;

use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SetReviewImageLocalizeTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sr-img';

    private const HUB = 'https://ea-hub.test';

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        Product::create(['slug' => 'img-ea', 'external_id' => 'e1', 'name' => 'I', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1]);
    }

    private function sync()
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/set-reviews/sync', [
            'product_slug' => 'img-ea', 'external_id' => 'e1',
            'content' => [
                'set_files' => [['body_md' => 'x ![x]('.self::HUB.'/storage/1/a.png) ![y](https://other.test/y.png)']],
                'images' => [['url' => self::HUB.'/storage/1/conversions/a-web.png', 'alt_text' => 'A']],
            ],
        ]);
    }

    public function test_draft_path_localizes_markdown_and_images(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);

        $this->sync()->assertCreated();

        $c = SetReview::first()->content;
        $this->assertMatchesRegularExpression('#!\[x\]\(https://api\.test/images/eas/img-ea/content/hub-\w+\.png\)#', $c['set_files'][0]['body_md']);
        $this->assertStringContainsString('(https://other.test/y.png)', $c['set_files'][0]['body_md']);
        $this->assertStringStartsWith('/images/eas/img-ea/gallery/hub-', $c['images'][0]['url']);
        $this->assertCount(2, Storage::disk('ea_images')->allFiles());
        $this->assertStringNotContainsString(self::HUB, json_encode($c));
    }

    public function test_api_returns_absolute_image_urls_for_published_review(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);
        $this->sync()->assertCreated();
        $sr = SetReview::first();
        $sr->update(['is_published' => true, 'status' => SetReview::PUBLISHED]);
        $c = $sr->content;
        $c['images'][] = ['url' => 'https://cdn.test/z.png'];
        $sr->update(['content' => $c]);

        $res = $this->getJson('/api/set-reviews/'.$sr->slug)->assertOk();

        $this->assertStringStartsWith('https://api.test/images/eas/img-ea/gallery/hub-', $res->json('data.content.images.0.url'));
        $this->assertSame('https://cdn.test/z.png', $res->json('data.content.images.1.url'));
        $this->assertStringNotContainsString(self::HUB, $res->getContent());
    }

    public function test_published_path_stores_localized_data_in_pending_draft_only(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);
        $live = SetReview::create(['slug' => 's', 'product_slug' => 'img-ea', 'product_id' => Product::first()->id, 'external_id' => 'e1', 'status' => SetReview::PUBLISHED, 'content' => ['k' => 'live']]);

        $this->sync()->assertOk()->assertJsonPath('pending_draft', true);

        $this->assertSame(['k' => 'live'], $live->fresh()->content);
        $data = ContentDraft::first()->data;
        $this->assertStringNotContainsString(self::HUB, json_encode($data));
        $this->assertStringContainsString('https://api.test/images/eas/img-ea/content/hub-', $data['content.set_files'][0]['body_md']);
    }

    public function test_failed_download_does_not_break_sync(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response('', 404)]);

        $this->sync()->assertCreated();

        $this->assertSame(self::HUB.'/storage/1/conversions/a-web.png', SetReview::first()->content['images'][0]['url']);
    }
}
