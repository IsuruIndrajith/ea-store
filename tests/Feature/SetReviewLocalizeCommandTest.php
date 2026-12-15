<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SetReviewLocalizeCommandTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://ea-hub.test';

    private SetReview $sr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $p = Product::create(['slug' => 'cmd-ea', 'external_id' => 'e9', 'name' => 'C', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1]);
        $this->sr = SetReview::create([
            'product_id' => $p->id, 'product_slug' => 'cmd-ea', 'external_id' => 'e9', 'slug' => 'cmd-settings', 'status' => 'published',
            'h1' => 'H', 'meta_title' => 'M', 'meta_description' => 'D',
            'content' => [
                'set_files' => [['body_md' => 'x ![x]('.self::HUB.'/storage/1/a.png)']],
                'images' => [['url' => self::HUB.'/storage/1/b.png', 'alt_text' => 'B']],
            ],
        ]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        Http::fake([self::HUB.'/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);
    }

    public function test_dry_run_reports_but_downloads_and_writes_nothing(): void
    {
        $before = $this->sr->fresh()->content;

        $this->artisan('products:localize-hub-images')
            ->expectsOutputToContain('[cmd-settings] would localize 2 hub image URL(s)')
            ->expectsOutputToContain('Set reviews: 1 published, 2 hub URL(s) would be localized')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('ea_images')->allFiles());
        $this->assertSame($before, $this->sr->fresh()->content);
    }

    public function test_apply_localizes_content_and_images_counts_and_is_idempotent(): void
    {
        $this->artisan('products:localize-hub-images', ['--apply' => true])
            ->expectsOutputToContain('Set reviews: 1 published, 2 hub URL(s) found, 2 localized, 0 failed')
            ->assertSuccessful();

        $c = $this->sr->fresh()->content;
        $this->assertStringStartsWith('/images/eas/cmd-ea/gallery/', $c['images'][0]['url']);
        $this->assertStringContainsString('https://api.test/images/eas/cmd-ea/content/', $c['set_files'][0]['body_md']);
        $this->assertCount(2, Storage::disk('ea_images')->allFiles());
        Http::assertSentCount(2);

        $this->artisan('products:localize-hub-images', ['--apply' => true])->assertSuccessful();
        Http::assertSentCount(2); // nothing new downloaded
        $this->assertSame($c, $this->sr->fresh()->content);
    }

    public function test_slug_option_limits_to_that_product_and_unpublished_rows_are_skipped(): void
    {
        $this->artisan('products:localize-hub-images', ['--apply' => true, '--slug' => 'other'])->assertSuccessful();
        Http::assertNothingSent();

        $this->sr->update(['status' => 'draft']);
        $this->artisan('products:localize-hub-images', ['--apply' => true])->assertSuccessful();
        Http::assertNothingSent();
    }
}
