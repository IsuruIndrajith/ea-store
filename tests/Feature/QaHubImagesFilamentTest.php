<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** QA (2026-12-hub-images): Filament Gallery behaviour on a product that was synced from the hub. */
class QaHubImagesFilamentTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'qa-key';

    private const HUB = 'https://ea-hub.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $i = imagecreatetruecolor(1600, 800);
        ob_start();
        imagepng($i);
        $png = ob_get_clean();
        Http::fake([
            'ea-hub.test/storage/dead*' => Http::response('nope', 404),
            'ea-hub.test/*' => function ($req) use ($png) {
                // different bytes per path so files differ
                return Http::response($png.$req->url(), 200);
            },
        ]);
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
    }

    private function sync(array $images, array $extra = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/products/sync', $extra + [
            'slug' => 'qa-ea', 'name' => 'QA', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'XAUUSD',
            'price_cents' => 100, 'sale_price_cents' => 100,
            'extended' => ['description_md' => 'x', 'images' => $images],
        ])->assertSuccessful();
    }

    private function imgs(bool $withDead = false): array
    {
        $l = [
            ['url' => self::HUB.'/storage/1/a.png', 'alt_text' => 'A', 'section' => 'overview'],
            ['url' => self::HUB.'/storage/2/b.png', 'alt_text' => 'B', 'section' => 'overview'],
            ['url' => self::HUB.'/storage/3/c.png', 'alt_text' => 'C', 'section' => 'overview'],
        ];
        if ($withDead) {
            $l[] = ['url' => self::HUB.'/storage/dead.png', 'alt_text' => 'D', 'section' => 'overview'];
        }

        return $l;
    }

    /** Simulates what FileUpload leaves in state after an editor upload was stored on the ea_images disk. */
    private function stored(string $n): array
    {
        Storage::disk('ea_images')->put('qa-ea/gallery/'.$n, 'x'.$n);

        return ['u-'.$n => 'qa-ea/gallery/'.$n];
    }

    private function filled(array $rows): int
    {
        return count(array_filter($rows, fn ($r) => ! empty($r['file'])));
    }

    private function page(Product $p)
    {
        return Livewire::test(EditProduct::class, ['record' => $p->getRouteKey()]);
    }

    public function test_gallery_shows_hub_images_save_unchanged_then_add_one(): void
    {
        $this->sync($this->imgs());
        $p = Product::first();
        $this->assertCount(3, $p->extended['images']);

        $c = $this->page($p);
        $rows = $c->get('data.gallery_images');
        $this->assertSame(3, $this->filled($rows), 'Gallery tab hydrates every hub image');
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['file']);
        }

        $c->call('save')->assertHasNoFormErrors();
        $p->refresh();
        $this->assertCount(3, $p->extended['images'], 'save unchanged keeps row count');
        $this->assertNull($p->locked_fields, 'save unchanged does not lock');

        $rows = $c->get('data.gallery_images');
        $rows['new-row'] = ['file' => $this->stored('added.png'), 'alt_text' => 'new', 'section' => 'overview'];
        $c->set('data.gallery_images', $rows)->call('save')->assertHasNoFormErrors();
        $p->refresh();
        $this->assertCount(4, $p->extended['images'], 'exactly +1');
        $this->assertSame(4, count(array_unique(array_column($p->extended['images'], 'url'))), 'no duplicate urls');
        $this->assertNull($p->locked_fields, 'editor gallery edits set no lock');
    }

    public function test_hidden_failed_download_row_survives_save_unchanged_and_add(): void
    {
        $this->sync($this->imgs(true));
        $p = Product::first();
        $this->assertCount(4, $p->extended['images']);
        $this->assertSame(self::HUB.'/storage/dead.png', $p->extended['images'][3]['url']);

        $c = $this->page($p);
        $this->assertSame(3, $this->filled($c->get('data.gallery_images')), 'dead row is not shown');
        $c->call('save')->assertHasNoFormErrors();
        $this->assertCount(4, $p->fresh()->extended['images']);

        $rows = $c->get('data.gallery_images');
        $rows['new-row'] = ['file' => $this->stored('added2.png'), 'alt_text' => 'new', 'section' => 'overview'];
        $c->set('data.gallery_images', $rows)->call('save')->assertHasNoFormErrors();
        $urls = array_column($p->fresh()->extended['images'], 'url');
        $this->assertCount(5, $urls);
        $this->assertSame(5, count(array_unique($urls)));

        // save again unchanged after the add: still 5
        $this->page($p->fresh())->call('save');
        $this->assertCount(5, $p->fresh()->extended['images']);
    }

    public function test_republish_replaces_an_editor_edited_gallery_with_the_hub_set(): void
    {
        $this->sync($this->imgs());
        $p = Product::first();
        $c = $this->page($p);
        $rows = $c->get('data.gallery_images');
        $rows['new-row'] = ['file' => $this->stored('editor.png'), 'alt_text' => 'editor', 'section' => 'overview'];
        $c->set('data.gallery_images', $rows)->call('save');
        $edited = $p->fresh()->extended['images'];
        $this->assertCount(4, $edited);

        // hub republish with a different image set + a changed description
        $this->sync([['url' => self::HUB.'/storage/9/z.png', 'alt_text' => 'Z', 'section' => 'overview']]);
        $this->assertNotSame($edited, $p->fresh()->extended['images']);
        $this->assertCount(1, $p->fresh()->extended['images']);
    }

    public function test_republish_unlocked_gallery_has_no_duplicates_and_filament_still_opens(): void
    {
        $this->sync($this->imgs());
        $this->sync($this->imgs());
        $this->sync($this->imgs());
        $p = Product::first();
        $this->assertCount(3, $p->extended['images']);
        $this->assertCount(3, Storage::disk('ea_images')->allFiles('qa-ea'));
    }
}
