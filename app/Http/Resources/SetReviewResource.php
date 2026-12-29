<?php

namespace App\Http\Resources;

use App\Support\Mql5Scrub;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SetReviewResource extends JsonResource
{
    private static function absUrl(?string $url): ?string
    {
        if (! $url || str_starts_with($url, 'http')) {
            return $url;
        }

        return rtrim(config('app.url'), '/').'/'.ltrim($url, '/');
    }

    private function contentWithAbsoluteImages(): mixed
    {
        $content = Mql5Scrub::images($this->content);
        foreach (['images', 'editor_images'] as $key) {
            if (is_array($content) && is_array($content[$key] ?? null)) {
                foreach ($content[$key] as $i => $img) {
                    if (is_array($img) && is_string($img['url'] ?? null)) {
                        $content[$key][$i]['url'] = self::absUrl($img['url']);
                    }
                }
            }
        }

        return $content;
    }

    public function toArray(Request $request): array
    {
        return Mql5Scrub::clean([
            'id' => $this->id,
            'slug' => $this->slug,
            'product_slug' => $this->product_slug,
            'h1' => $this->h1,
            'meta_title' => $this->meta_title,
            'meta_description' => $this->meta_description,
            'focus_keyword' => $this->focus_keyword,
            'thumbnail_url' => self::absUrl(Mql5Scrub::clean($this->thumbnail_url)),
            'robots' => $this->robots,
            'og_image' => ProductResource::ogImageUrl($this->og_image),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'is_published' => $this->is_published,
        ]) + ['content' => $this->contentWithAbsoluteImages()];
    }
}
