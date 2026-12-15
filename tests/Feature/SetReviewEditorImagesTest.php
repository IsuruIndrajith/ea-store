<?php

namespace Tests\Feature;

use App\Filament\Resources\SetReviewResource\Pages\EditSetReview;
use App\Filament\Resources\SetReviewResource\Pages\EditSetReviewDraft;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SetReviewEditorImagesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ei-key';

    private const EXT = 'ea-hub:ea:7';

    private const MINE = [['url' => '/images/eas/ei-ea/set-review/mine.png', 'alt_text' => 'Mine']];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);
    }

    private function review(string $status, array $content = []): SetReview
    {
        $p = Product::create([
            'slug' => 'ei-ea', 'external_id' => self::EXT, 'name' => 'EI', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X',
            'price_cents' => 1, 'sale_price_cents' => 1, 'status' => 'published', 'sku' => 'T10EA-0007', 'meta_title' => 'T', 'meta_description' => 'D',
        ]);

        return SetReview::create([
            'product_id' => $p->id, 'product_slug' => 'ei-ea', 'external_id' => self::EXT, 'slug' => 'ei-settings', 'status' => $status,
            'h1' => 'H1', 'meta_title' => 'MT', 'meta_description' => 'MD', 'content' => $content + ['risk_disclaimer' => 'Risk.', 'final_verdict' => 'V'],
        ]);
    }

    private function resend(array $content = [])
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/set-reviews/sync', [
            'external_id' => self::EXT, 'product_slug' => 'ei-ea', 'h1' => 'Gen H1',
            'content' => $content + ['final_verdict' => 'GEN V', 'editor_images' => [['url' => '/images/eas/evil.png', 'alt_text' => 'hub']]],
        ]);
    }

    public function test_live_edit_stores_uploads_as_editor_images_and_removal_clears_them(): void
    {
        $r = $this->review('draft');
        Storage::disk('ea_images')->put('ei-ea/set-review/a.png', 'x');
        $file = ['u1' => 'ei-ea/set-review/a.png'];

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->fillForm(['editor_images' => [['file' => $file, 'alt_text' => 'First'], ['file' => $file, 'alt_text' => 'Second']]])
            ->call('save')->assertHasNoFormErrors();

        $imgs = $r->fresh()->content['editor_images'];
        $this->assertCount(2, $imgs);
        $this->assertSame('/images/eas/ei-ea/set-review/a.png', $imgs[0]['url']);
        $this->assertSame(['First', 'Second'], array_column($imgs, 'alt_text'));
        Storage::disk('ea_images')->assertExists(substr($imgs[0]['url'], strlen('/images/eas/')));

        Livewire::test(EditSetReview::class, ['record' => $r->getRouteKey()])
            ->assertFormSet(['editor_images' => fn ($v) => count($v) === 2])
            ->fillForm(['editor_images' => []])->call('save');

        $this->assertSame([], $r->fresh()->content['editor_images']);
        $this->assertSame('V', $r->fresh()->content['final_verdict']);
    }

    public function test_hub_resend_keeps_editor_images_on_draft_and_in_review_rows(): void
    {
        foreach (['draft', 'in_review'] as $status) {
            $r = $this->review($status, ['editor_images' => self::MINE]);
            $this->resend()->assertSuccessful();
            $c = $r->fresh()->content;
            $this->assertSame(self::MINE, $c['editor_images']);
            $this->assertSame('GEN V', $c['final_verdict']);
            $r->delete();
            Product::query()->delete();
        }
    }

    public function test_hub_resend_never_adds_editor_images_when_row_has_none(): void
    {
        $r = $this->review('draft');
        $this->resend()->assertSuccessful();
        $this->assertArrayNotHasKey('editor_images', $r->fresh()->content);
    }

    public function test_published_resend_goes_to_draft_without_editor_images_and_keeps_edited_draft_value(): void
    {
        $r = $this->review('published', ['editor_images' => self::MINE]);
        $this->resend()->assertOk()->assertJsonPath('pending_draft', true);
        $d = ContentDraft::first();
        $this->assertArrayNotHasKey('content.editor_images', $d->data);
        $this->assertSame(self::MINE, $r->fresh()->content['editor_images']);

        $edited = [['url' => '/images/eas/ei-ea/set-review/edited.png', 'alt_text' => 'Edited']];
        $d->saveFromForm(['content' => ['editor_images' => $edited]]);
        $this->resend(['final_verdict' => 'GEN V2'])->assertOk();

        $d->refresh();
        $this->assertSame($edited, $d->data['content.editor_images']);
        $this->assertSame('GEN V2', $d->data['content.final_verdict']);
        $this->assertSame($edited, $d->shadow()->content['editor_images']);
    }

    public function test_draft_edit_of_published_review_saves_and_publish_carries_editor_images(): void
    {
        $r = $this->review('published', ['editor_images' => self::MINE]);
        $this->resend()->assertOk();
        $file = ['u2' => 'ei-ea/set-review/b.png'];
        Storage::disk('ea_images')->put('ei-ea/set-review/b.png', 'x');

        Livewire::test(EditSetReviewDraft::class, ['record' => $r->getRouteKey()])
            ->assertFormSet(['editor_images' => fn ($v) => count($v) === 1])
            ->fillForm(['editor_images' => [['file' => $file, 'alt_text' => 'Draft shot']]])
            ->call('save')->assertHasNoFormErrors();

        $d = ContentDraft::first();
        $this->assertSame('Draft shot', $d->data['content.editor_images'][0]['alt_text']);
        $this->assertSame(self::MINE, $r->fresh()->content['editor_images'], 'live row untouched until publish');

        $d->publish();
        $live = $r->fresh()->content['editor_images'];
        $this->assertCount(1, $live);
        $this->assertSame('Draft shot', $live[0]['alt_text']);
        $this->assertSame('GEN V', $r->fresh()->content['final_verdict']);
    }

    public function test_api_returns_absolute_editor_image_urls_and_existing_fields(): void
    {
        $r = $this->review('published', ['editor_images' => self::MINE, 'images' => [['url' => '/images/eas/ei-ea/gallery/h.png', 'alt_text' => 'H']]]);

        $res = $this->getJson('/api/set-reviews/ei-settings')->assertOk();
        $res->assertJsonPath('data.content.editor_images.0.url', 'https://api.test/images/eas/ei-ea/set-review/mine.png')
            ->assertJsonPath('data.content.editor_images.0.alt_text', 'Mine')
            ->assertJsonPath('data.content.images.0.url', 'https://api.test/images/eas/ei-ea/gallery/h.png')
            ->assertJsonPath('data.h1', 'H1')
            ->assertJsonPath('data.content.final_verdict', 'V');
    }
}
