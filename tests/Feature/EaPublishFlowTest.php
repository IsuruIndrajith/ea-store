<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\SetReviewResource\Pages\EditSetReview;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use App\Models\User;
use App\Services\Mql5Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** 2026-12 EA publish flow: hub -> store -> edit -> publish. */
class EaPublishFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => 'k', 'services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
    }

    private function product(array $a = []): Product
    {
        return Product::create($a + ['slug' => 'pf-ea', 'external_id' => 'ea-hub:ea:1', 'name' => 'PF', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'meta_title' => 'T', 'meta_description' => 'D']);
    }

    private function review(Product $p, array $content = [], string $status = 'draft'): SetReview
    {
        return SetReview::create(['product_id' => $p->id, 'product_slug' => $p->slug, 'external_id' => 'ea-hub:ea:1', 'slug' => 'pf-settings', 'status' => $status,
            'h1' => 'H', 'meta_title' => 'T', 'meta_description' => 'D', 'content' => $content + ['risk_disclaimer' => 'Risk.', 'final_verdict' => 'V']]);
    }

    /** A picture with $words drawn on it, stored on the image disk. */
    private function picture(string $path, string $words, string $format = 'png'): string
    {
        $i = imagecreatetruecolor(400, 200);
        imagefill($i, 0, 0, 0xFFFFFF);
        imagestring($i, 5, 20, 80, $words, 0);
        ob_start();
        $format === 'webp' ? imagewebp($i, null, 90) : imagepng($i);
        Storage::disk('ea_images')->put($path, ob_get_clean());

        return "/images/eas/$path";
    }

    public function test_hub_screenshots_can_be_edited_and_a_resend_does_not_bring_them_back(): void
    {
        $a = $this->picture('pf-ea/gallery/hub-a.png', 'A');
        $b = $this->picture('pf-ea/gallery/hub-b.png', 'B');
        $row = fn ($u) => ['url' => $u, 'alt_text' => 'x', 'section' => 'set_file'];
        $r = $this->review($this->product(), ['images' => [$row($a), $row($b), ['url' => 'https://cdn.test/other.png', 'section' => 'x']]]);

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->assertFormSet(['editor_images' => fn ($v) => count($v) === 2])
            ->fillForm(['editor_images' => [['file' => ['u' => 'pf-ea/gallery/hub-b.png'], 'alt_text' => 'Kept']]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame([['url' => $b, 'alt_text' => 'Kept']], $r->fresh()->content['editor_images']);
        $this->assertSame(['https://cdn.test/other.png'], array_column($r->fresh()->content['images'], 'url'));

        foreach (['draft', 'published'] as $status) {
            $r->forceFill(['status' => $status])->saveQuietly();
            $this->withToken('k')->postJson('/api/internal/set-reviews/sync', ['external_id' => 'ea-hub:ea:1', 'product_slug' => 'pf-ea', 'h1' => 'H2',
                'content' => ['final_verdict' => 'V2', 'images' => [$row($a), $row($b)]]])->assertOk();
            $shown = $status === 'draft' ? $r->fresh() : ContentDraft::first()->shadow();
            $this->assertSame([$b], array_column($shown->content['editor_images'], 'url'));
            $this->assertNotContains($a, array_column($shown->content['images'] ?? [], 'url'));
        }
    }

    public function test_a_picture_that_still_points_to_the_hub_blocks_publishing(): void
    {
        $md = '![x]('.self::HUB.'/storage/157/a.webp)';
        $p = $this->product(['sku' => 'T10EA-0001', 'extended' => ['description_md' => $md]]);
        $r = $this->review($p, ['load_set_steps' => [['platform' => 'MT5', 'steps' => $md]]]);
        $this->assertStringContainsString('still points to ea-hub', implode($p->missingForPublish()));
        $this->assertStringContainsString('still points to ea-hub', implode($r->missingForPublish()));

        $p->update(['extended' => ['description_md' => '![x](/images/eas/pf-ea/content/a.webp)']]);
        $this->assertSame([], $p->missingForPublish());
    }

    public function test_publishing_the_product_can_publish_its_settings_page(): void
    {
        $p = $this->product();
        $r = $this->review($p);
        $page = Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);
        $page->callAction('publish', ['with_set_review' => true])->assertHasNoActionErrors();
        $this->assertSame(['published', 'published', 'T10EA-0001'], [$p->fresh()->status, $r->fresh()->status, $p->fresh()->sku]);

        // Without the tick only the product goes live; an incomplete review never blocks the product.
        $p->fresh()->transitionTo('draft', auth()->user()); // takes its settings page offline too
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->callAction('publish', ['with_set_review' => false]);
        $this->assertSame(['published', 'draft'], [$p->fresh()->status, $r->fresh()->status]);
        $p->fresh()->transitionTo('draft', auth()->user());
        $r->fresh()->update(['content' => []]);
        Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()])->callAction('publish', ['with_set_review' => true])
            ->assertNotified('The settings page is not published');
        $this->assertSame(['published', 'draft'], [$p->fresh()->status, $r->fresh()->status]);
    }

    public function test_mql5_figures_are_fetched_after_a_sync_and_a_failure_does_not_break_it(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $seen = [];
        $this->partialMock(Mql5Widget::class, function ($m) use (&$seen) {
            $m->shouldReceive('refresh')->andReturnUsing(function ($s) use (&$seen) {
                $seen[] = $s->mql5_signal_id;

                return false;
            });
        });
        $send = fn () => $this->withToken('k')->postJson('/api/internal/products/sync', ['slug' => 'pf-ea', 'external_id' => 'ea-hub:ea:1', 'name' => 'PF', 'version' => 'v1',
            'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1, 'signals' => [['mql5_signal_id' => 11]]])->assertSuccessful();
        $send();
        $this->app->terminate();
        $this->assertContains(11, $seen);

        Product::first()->signals()->update(['widget_fetched_at' => now()]);
        $seen = [];
        $send();
        $this->app->terminate();
        $this->assertSame([], $seen);
    }

    public function test_repeated_pictures_are_removed_once_and_look_alikes_stay(): void
    {
        $text = $this->picture('pf-ea/content/a.png', 'Balance 189.80');
        $copy = $this->picture('pf-ea/gallery/a.webp', 'Balance 189.80', 'webp');
        $like = $this->picture('pf-ea/gallery/b.png', 'Balance 123.45');
        $p = $this->product(['extended' => ['description_md' => "A\n\n![a](https://api.test$text)", 'images' => [['url' => $copy], ['url' => $like]]]]);
        $r = $this->review($p, ['editor_images' => [['url' => $text, 'alt_text' => 'e']], 'images' => [['url' => $copy, 'section' => 'set_file']],
            'load_set_steps' => [['platform' => 'MT5', 'steps' => "1. Open\n\n![s]($copy)\n\n2. Load ![l]($like)"]]]);
        $before = [$p->fresh()->extended, $r->fresh()->content];

        $this->artisan('pictures:remove-repeats')->expectsOutputToContain('Would remove 3')->assertSuccessful();
        $this->assertSame($before, [$p->fresh()->extended, $r->fresh()->content]);

        $this->artisan('pictures:remove-repeats', ['--apply' => true])->assertSuccessful();
        $this->assertSame([$like], array_column($p->fresh()->extended['images'], 'url'));
        $c = $r->fresh()->content;
        $this->assertSame([], $c['images']);
        $this->assertSame("1. Open\n\n2. Load ![l]($like)", $c['load_set_steps'][0]['steps']);
        Storage::disk('ea_images')->assertExists('pf-ea/gallery/a.webp');
        $this->artisan('pictures:remove-repeats')->expectsOutputToContain('Would remove 0');
    }
}
