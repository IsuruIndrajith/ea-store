<?php

namespace Tests\Feature;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\HubImageLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HubImageLocalizeTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-internal-key-sync';

    private const HUB = 'https://ea-hub.test';

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
    }

    private function sync(array $ext, array $o = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $o + [
            'slug' => 'img-ea', 'name' => 'Img', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 100, 'sale_price_cents' => 100, 'extended' => $ext,
        ]);
    }

    private function ext(): array
    {
        return [
            'description_md' => 'Hi ![a]('.self::HUB.'/storage/9/c.png) ![b](https://evil.test/x.png)',
            'images' => [
                ['url' => self::HUB.'/storage/1/a.png', 'alt_text' => 'A', 'section' => 'overview'],
                ['url' => self::HUB.'/storage/2/b.png', 'alt_text' => 'B', 'section' => 'overview'],
            ],
        ];
    }

    public function test_sync_downloads_images_rewrites_markdown_and_is_idempotent(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);

        $this->sync($this->ext());
        $this->sync($this->ext());

        $ext = Product::first()->extended;
        $this->assertCount(2, $ext['images']);
        foreach ($ext['images'] as $i) {
            $this->assertStringStartsWith('/images/eas/img-ea/gallery/hub-', $i['url']);
            Storage::disk('ea_images')->assertExists(substr($i['url'], strlen('/images/eas/')));
        }
        $this->assertCount(3, Storage::disk('ea_images')->allFiles());
        $this->assertStringContainsString('(https://api.test/images/eas/img-ea/content/hub-', $ext['description_md']);
        $this->assertStringContainsString('https://evil.test/x.png', $ext['description_md']);
        // second sync hit the network only on the first pass (3 downloads)
        Http::assertSentCount(3);
        Product::first()->update(['status' => 'published']);
        $api = $this->getJson('/api/products/img-ea')->json();
        $this->assertStringStartsWith('https://api.test/images/eas/img-ea/gallery/', $api['data']['extended']['images'][0]['url']);
    }

    public function test_foreign_host_oversize_and_non_image_are_not_stored_and_sync_survives(): void
    {
        Http::fake([
            'ea-hub.test/storage/1/*' => Http::response(str_repeat('a', HubImageLocalizer::MAX_BYTES + 1), 200),
            'ea-hub.test/storage/2/*' => Http::response('<html>nope</html>', 200),
            'ea-hub.test/storage/3/*' => Http::response('', 404),
        ]);
        $imgs = [
            ['url' => self::HUB.'/storage/1/a.png'], ['url' => self::HUB.'/storage/2/b.png'],
            ['url' => self::HUB.'/storage/3/c.png'], ['url' => 'https://evil.test/d.png'],
        ];

        $this->sync(['images' => $imgs])->assertCreated();

        $this->assertSame(array_column($imgs, 'url'), array_column(Product::first()->extended['images'], 'url'));
        $this->assertSame([], Storage::disk('ea_images')->allFiles());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.test'));
        $this->assertSame('https://evil.test/d.png', ProductResourceProbe::abs('https://evil.test/d.png'));
    }

    public function test_backfill_dedupes_seeded_three_local_plus_three_hub_rows(): void
    {
        Http::fake(['ea-hub.test/storage/1/*' => Http::response($this->png, 200), 'ea-hub.test/*' => Http::response('', 404)]);
        $disk = Storage::disk('ea_images');
        $rows = [];
        foreach ([1, 2, 3] as $n) {
            $png = $this->png.str_repeat("\0", $n - 1); // distinct content per image
            $disk->put("bf/gallery/l$n.png", $png);
            $rows[] = ['url' => "/images/eas/bf/gallery/l$n.png", 'alt_text' => "I$n", 'section' => 'overview'];
        }
        foreach ([1, 2, 3] as $n) {
            $rows[] = ['url' => self::HUB."/storage/$n/x.png", 'alt_text' => "I$n", 'section' => 'overview'];
        }
        Product::create(['slug' => 'bf', 'name' => 'B', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'is_active' => true, 'extended' => ['images' => $rows]]);

        $this->artisan('products:localize-hub-images', ['--slug' => 'bf'])->assertSuccessful();
        $this->assertCount(6, Product::first()->extended['images']);

        $this->artisan('products:localize-hub-images', ['--slug' => 'bf', '--apply' => true])->assertSuccessful();
        $out = Product::first()->extended['images'];
        $this->assertCount(3, $out, json_encode($out));
        $this->assertSame(['I1', 'I2', 'I3'], array_column($out, 'alt_text'));
    }

    public function test_backfill_apply_leaves_no_orphan_file_for_dropped_duplicate(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);
        Storage::disk('ea_images')->put('od/gallery/l1.png', $this->png);
        Product::create(['slug' => 'od', 'name' => 'B', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'is_active' => true, 'extended' => ['images' => [
                ['url' => '/images/eas/od/gallery/l1.png', 'alt_text' => 'I'],
                ['url' => self::HUB.'/storage/1/x.png', 'alt_text' => 'I'],
            ]]]);

        $this->artisan('products:localize-hub-images', ['--apply' => true])->assertSuccessful();

        $this->assertCount(1, Product::first()->extended['images']);
        $this->assertSame(['od/gallery/l1.png'], Storage::disk('ea_images')->allFiles());
    }

    public function test_hostile_slug_is_rejected_with_422(): void
    {
        Http::fake();
        $this->sync(['images' => [['url' => self::HUB.'/storage/1/a.png']]], ['slug' => '../../x'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_allow_list_requires_same_scheme_host_and_port(): void
    {
        $this->assertTrue(HubImageLocalizer::isHubUrl(self::HUB.'/a.png'));
        $this->assertTrue(HubImageLocalizer::isHubUrl('https://EA-HUB.test:443/a.png'));
        $this->assertFalse(HubImageLocalizer::isHubUrl('https://ea-hub.test:8443/a.png'));
        $this->assertFalse(HubImageLocalizer::isHubUrl('http://ea-hub.test/a.png'));
        $this->assertFalse(HubImageLocalizer::isHubUrl('https://ea-hub.test.evil.test/a.png'));
    }

    public function test_locked_fields_do_not_stop_hub_images_being_downloaded(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);
        Product::create(['slug' => 'img-ea', 'name' => 'Img', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'status' => 'draft',
            'locked_fields' => ['extended.images', 'extended.description_md'],
            'extended' => ['images' => [['url' => '/images/eas/img-ea/gallery/mine.png']], 'description_md' => 'mine']]);

        $this->sync($this->ext())->assertSuccessful();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'ea-hub.test'));
        $this->assertNotSame('mine', Product::first()->extended['description_md']);
    }
}

class ProductResourceProbe
{
    public static function abs(string $u): ?string
    {
        return ProductResource::absUrl($u);
    }

    public function test_sync_reports_images_that_could_not_be_copied(): void
    {
        Http::fake([
            'ea-hub.test/storage/1/*' => Http::response($this->png, 200),
            'ea-hub.test/*' => Http::response('nope', 404),
        ]);

        $res = $this->sync($this->ext())->assertOk();

        $res->assertJsonPath('images.failed', 2)->assertJsonPath('images.localized', 1);
        $this->assertEqualsCanonicalizing(
            [self::HUB.'/storage/2/b.png', self::HUB.'/storage/9/c.png'],
            $res->json('images.failed_urls'),
        );
        // the draft keeps the hub URL for the failed image
        $this->assertSame(self::HUB.'/storage/2/b.png', Product::first()->extended['images'][1]['url']);
    }

    public function test_sync_reports_zero_failures_when_all_images_are_copied(): void
    {
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);

        $this->sync($this->ext())->assertJsonPath('images.failed', 0)->assertJsonPath('images.failed_urls', []);
    }
}
