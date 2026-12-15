<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SetReviewImageLocalizeQaTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'qa-key';

    private const HUB = 'https://ea-hub.test';

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ea_store.internal_key' => self::KEY, 'services.hub.url' => self::HUB, 'app.url' => 'https://api.test']);
        Storage::fake('ea_images');
        $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        Product::create(['slug' => 'img-ea', 'external_id' => 'e1', 'name' => 'I', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 1, 'sale_price_cents' => 1]);
        Http::fake(['ea-hub.test/*' => Http::response($this->png, 200)]);
    }

    private function sync($content)
    {
        return $this->withToken(self::KEY)->postJson('/api/internal/set-reviews/sync', ['product_slug' => 'img-ea', 'external_id' => 'e1', 'content' => $content]);
    }

    public function test_nested_and_edge_inputs(): void
    {
        $h = self::HUB;
        $r = $this->sync([
            'set_files' => [['body_md' => "a ![a]($h/storage/2/q.png?v=3 \"t\") b"]],
            'faqs' => [['answer' => "![f]($h/storage/3/f.png)", 'deep' => ['x' => ["![d]($h/storage/4/d.png)"]]]],
            'note' => "visit $h/page for info, not an image",
            'images' => [['url' => "$h/storage/5/i.png?x=1"], 'str', ['url' => null]],
        ])->assertCreated();
        $c = SetReview::first()->content;
        $j = json_encode($c);
        $this->assertStringNotContainsString('storage/2/q.png', $j);
        $this->assertStringContainsString('"t"', $c['set_files'][0]['body_md']);
        $this->assertStringContainsString("$h/page", $c['note']);
        $this->assertStringNotContainsString("$h/storage", $j);
        $files1 = Storage::disk('ea_images')->allFiles();
        $this->sync([
            'set_files' => [['body_md' => "a ![a]($h/storage/2/q.png?v=3 \"t\") b"]],
            'faqs' => [['answer' => "![f]($h/storage/3/f.png)", 'deep' => ['x' => ["![d]($h/storage/4/d.png)"]]]],
            'note' => 'n', 'images' => [['url' => "$h/storage/5/i.png?x=1"]],
        ]);
        $this->assertEqualsCanonicalizing($files1, Storage::disk('ea_images')->allFiles());
        $this->assertCount(4, $files1);
    }

    public function test_content_null_and_images_not_array(): void
    {
        $this->sync(null)->assertStatus(201);
        SetReview::query()->delete();
        $this->sync(['images' => 'oops', 'x' => 5])->assertCreated();
        $this->assertSame('oops', SetReview::first()->content['images']);
    }
}
