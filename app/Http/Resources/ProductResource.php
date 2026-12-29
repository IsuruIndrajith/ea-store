<?php

namespace App\Http\Resources;

use App\Services\CheckoutUrlBuilder;
use App\Support\Mql5Scrub;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class ProductResource extends JsonResource
{
    public static function absUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $apiBase = rtrim(config('app.url'), '/');
        // Re-base only our own local paths served under /images/; foreign absolute URLs stay as they are.
        if (preg_match('#^https?://[^/]+(/images/.*)$#s', $url, $m)) {
            $url = $m[1];
        } elseif (str_starts_with($url, 'http')) {
            return $url;
        }

        return $apiBase.'/'.ltrim($url, '/');
    }

    /** og_image is stored relative to the ea_images disk (Filament upload); serve it under /images/eas/. */
    public static function ogImageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'http') || str_starts_with($path, '/') ? self::absUrl($path) : self::absUrl('/images/eas/'.$path);
    }

    private static function fixExtendedImages(?array $extended): ?array
    {
        if (! $extended) {
            return $extended;
        }
        if (isset($extended['images']) && is_array($extended['images'])) {
            $extended['images'] = array_map(function ($img) {
                if (isset($img['url'])) {
                    $img['url'] = self::absUrl($img['url']);
                }

                return $img;
            }, $extended['images']);
        }

        return $extended;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'sku' => $this->sku,
            'name' => $this->name,
            'thumbnail_url' => self::absUrl(Mql5Scrub::clean($this->thumbnail_url)),
            'version' => $this->version,
            'platform' => $this->platform,
            'market' => $this->market,
            'categories' => $this->whenLoaded('categories', fn () => $this->categories->pluck('slug')->values()),
            'ea_categories' => $this->whenLoaded('eaCategories', fn () => $this->eaCategories->where('is_active', true)->sortBy('sort_order')->pluck('slug')->values()),
            'currency_pairs' => $this->whenLoaded('currencyPairs', fn () => $this->currencyPairs->where('is_active', true)->sortBy('sort_order')->pluck('slug')->values()),
            'price' => $this->price_cents / 100,
            'sale_price' => $this->sale_price_cents / 100,
            'growth' => (float) $this->growth,
            'drawdown' => (float) $this->drawdown,
            'rating' => (float) $this->rating,
            'reviews' => $this->reviews,
            'hue' => $this->hue,
            'description' => $this->description,
            'short_description' => Mql5Scrub::clean($this->short_description
                ?? $this->extended['short_description']
                ?? null),
            'meta_title' => Mql5Scrub::clean($this->meta_title),
            'meta_description' => Mql5Scrub::clean($this->meta_description),
            'robots' => $this->robots,
            'live_signal_url' => $this->has_primary_signal ? '/live-signal-ea/'.$this->slug : null,
            'og_image' => self::ogImageUrl($this->og_image),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'features' => Mql5Scrub::clean($this->features ?? []),
            // Shown as a button next to Buy: never sends a buyer to the MQL5 shop.
            'vendor_url' => Mql5Scrub::clean($this->vendor_url),
            'myfxbook_link' => Mql5Scrub::clean($this->myfxbook_link),
            'buy_url' => app(CheckoutUrlBuilder::class)->build($this->checkout_product_id, $this->checkout_variation_id, $this->slug, 'product_page'),
            'extended' => self::fixExtendedImages($this->extended === null ? null : array_replace(
                Mql5Scrub::clean($this->extended),
                // Only these two are shown as Markdown; the rest is printed as it is.
                Arr::only($this->extended, ['description_md', 'faqs']),
            )),
            // set_review_data: prefer the dedicated set_reviews table, fall back to legacy column
            'set_review_data' => $this->whenLoaded('setReview', function () {
                $sr = $this->setReview;
                if (! $sr) {
                    return Mql5Scrub::images($this->set_review_data);
                }
                // A draft or in-review set review is not public, content included.
                if (! $sr->is_published) {
                    return null;
                }
                // Merge the top-level SEO fields into the content array so the
                // existing SetReviewTab component receives one flat object.
                $content = Mql5Scrub::images($sr->content ?? []);
                $content['recommended_slug'] = $sr->slug;
                $content['suggested_h1'] = Mql5Scrub::clean($sr->h1);
                $content['focus_keyword'] = $sr->focus_keyword;
                $content['meta_description'] = Mql5Scrub::clean($sr->meta_description);

                return $content;
            }, fn () => Mql5Scrub::images($this->set_review_data)),
            'set_review_slug' => $this->whenLoaded('setReview', fn () => $this->setReview?->is_published ? $this->setReview->slug : null),
            'is_purchasable' => $this->is_active
                && $this->price_cents > 0
                && $this->sale_price_cents > 0
                && $this->sale_price_cents <= $this->price_cents
                && $this->file_path !== null
                && Storage::disk('local')->exists($this->file_path),
        ];
    }
}
