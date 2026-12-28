<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\Redirect;
use App\Models\SetReview;
use App\Services\HubImageLocalizer;
use App\Services\Mql5Widget;
use App\Services\TaxonomySync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProductSyncController extends Controller
{
    private ?HubImageLocalizer $localizer = null;

    public function __invoke(Request $request): ProductResource|JsonResponse
    {
        set_time_limit(120); // the hub images are downloaded one by one (15s each at most); matches the hub client timeout

        $data = $request->validate([
            'external_id' => ['nullable', 'string', 'max:191'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'name' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:50'],
            'platform' => ['required', 'string', 'max:50'],
            'market' => ['required', 'string', 'max:100'],
            'categories' => ['array'],
            'categories.*' => ['string'],
            'price_cents' => ['required', 'integer', 'min:0'],
            'sale_price_cents' => ['required', 'integer', 'min:0'],
            'hue' => ['integer', 'min:0', 'max:360'],
            'growth' => ['numeric'],
            'drawdown' => ['numeric'],
            'description' => ['nullable', 'string'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'short_description' => ['nullable', 'string'],
            'features' => ['array'],
            'features.*' => ['string'],
            'vendor_url' => ['nullable', 'string', 'max:500'],
            'myfxbook_link' => ['nullable', 'string', 'max:500'],
            'thumbnail_url' => ['nullable', 'string', 'max:500'],
            'extended' => ['nullable', 'array'],
            'set_review_data' => ['nullable', 'array'],
            'checkout_product_id' => ['nullable', 'string', 'max:20'],
            'checkout_variation_id' => ['nullable', 'string', 'max:20'],
            'signals' => ['sometimes', 'array', 'max:20'],
            'signals.*.mql5_signal_id' => ['required', 'integer', 'min:1'],
            'sku_suggestion' => ['nullable', 'string', 'max:32'],
        ] + TaxonomySync::RULES);

        TaxonomySync::validate($data);

        // The import token can never change visibility: these keys are dropped and logged.
        $ignored = array_values(array_intersect(['status', 'is_active', 'published_at', 'sku'], array_keys($request->all())));
        if ($ignored) {
            Log::warning('product sync: ignored publish fields', ['external_id' => $data['external_id'] ?? null, 'slug' => $data['slug'], 'keys' => $ignored]);
        }

        $match = $this->match($data);
        if ($match === false) {
            $owner = Product::where('slug', $data['slug'])->first() ?? Redirect::productBehind($data['slug']);
            $suggested = Product::freeSlug($data['slug']);

            return response()->json([
                'message' => "The slug \"{$data['slug']}\" is already used by another product ({$owner->name}, {$owner->external_id}). "
                    ."Nothing was changed. If this is a new version of that EA, update that EA in ea-hub instead of creating a new one; otherwise rename this EA. Suggested free slug: {$suggested}.",
                'errors' => ['slug' => ['Slug already used by another product.']],
                'suggested_slug' => $suggested,
            ], 422);
        }
        // Published: the live row is never touched; the new content waits as a pending draft. In review counts as draft.
        if ($match && $match->status === Product::PUBLISHED) {
            return $this->pendingDraft($match, $data, $ignored);
        }

        // Editor-owned once set: stored gallery wins, so the hub's images are dropped before they are downloaded.
        if ($match && ! empty($match->extended['images'])) {
            unset($data['extended']['images']);
        }
        $data = $this->localizeImages($data, $match);

        $resource = DB::transaction(fn () => $this->store($data, $match, $ignored));

        // A failed copy keeps the hub URL in the draft; tell the caller so it is not mistaken for a clean send.
        $failed = array_values($this->localizer?->failedUrls ?? []);

        return $resource->additional($resource->additional + ['images' => [
            'localized' => $this->localizer?->localized ?? 0,
            'failed' => count($failed),
            'failed_urls' => array_slice($failed, 0, 20),
        ]]);
    }

    /** external_id first, then an unowned slug. null = create, false = slug owned by another external_id. */
    private function match(array $data): Product|false|null
    {
        $ext = $data['external_id'] ?? null;
        if ($ext !== null && $p = Product::where('external_id', $ext)->first()) {
            return $p;
        }
        $bySlug = Product::where('slug', $data['slug'])->first();
        if (! $bySlug) {
            // The slug may be the old URL of a renamed product (hub keeps the versioned slug): see Redirect::claimableBehind.
            return Redirect::claimableBehind($data['slug'], $ext);
        }

        // Without an external_id a slug match is only allowed on an unowned product: an owned draft is never taken over.
        if ($bySlug->external_id !== null && ($ext !== null || $bySlug->status === Product::DRAFT)) {
            return false;
        }
        if ($ext !== null && $bySlug->status !== Product::DRAFT) {
            Log::warning('product sync: unowned live product claimed by slug', ['product_id' => $bySlug->id, 'external_id' => $ext, 'status' => $bySlug->status]);
        }

        return $bySlug;
    }

    /** Published product: only the identity link changes on the live row; content goes to the pending draft. */
    private function pendingDraft(Product $p, array $data, array $ignored): JsonResponse
    {
        if ($p->external_id === null && ($data['external_id'] ?? null) !== null) {
            $p->update(['external_id' => $data['external_id']]);
        }
        $this->attachOrphanSetReview($p, $data['slug']);
        // Images are never taken into a draft; markdown images inside the text are still copied locally.
        unset($data['thumbnail_url'], $data['extended']['images'], $data['set_review_data']);
        $data = $this->localizeImages($data, $p);
        $this->syncSignals($p, $data);
        $draft = ContentDraft::receive($p, $data['external_id'] ?? null, $data);

        return response()->json(['pending_draft' => true, 'draft_id' => $draft->id, 'data' => ['id' => $p->id], 'ignored_fields' => $ignored]);
    }

    /** Live signal list, not draft content: upsert by id (editor fields untouched), drop the ones no longer sent. Missing key = untouched. */
    private function syncSignals(Product $p, array $data): void
    {
        if (! array_key_exists('signals', $data)) {
            return;
        }
        DB::transaction(function () use ($p, $data) {
            $ids = collect($data['signals'])->pluck('mql5_signal_id')->map(fn ($i) => (int) $i)->unique()->values();
            $gone = $p->signals()->whereNotIn('mql5_signal_id', $ids)->pluck('mql5_signal_id')->all();
            if ($gone) {
                Log::warning('product sync: signals deleted', ['slug' => $p->slug, 'mql5_signal_ids' => $gone]);
                $p->signals()->whereNotIn('mql5_signal_id', $ids)->delete();
            }
            foreach ($ids as $id) {
                $p->signals()->firstOrCreate(['mql5_signal_id' => $id]);
            }
            if ($ids->isNotEmpty() && ! $p->signals()->where('is_primary', true)->exists()) {
                $p->signals()->where('mql5_signal_id', $ids->first())->first()->update(['is_primary' => true]);
            }
        });
        // First figures right away, after the hub has its answer; signals:refresh keeps them up to date.
        dispatch(fn () => $p->signals()->whereNull('widget_fetched_at')->get()->each(fn ($s) => app(Mql5Widget::class)->refresh($s)))->afterResponse();
    }

    /** A set review sent before its product has product_id NULL: attach it once the product exists (same external_id or hub slug). */
    private function attachOrphanSetReview(Product $p, string $hubSlug): void
    {
        if (SetReview::where('product_id', $p->id)->exists()) {
            return;
        }
        // Only unowned rows (no external_id) match by slug; an owned row must match by its external_id.
        SetReview::whereNull('product_id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('external_id')->where('product_slug', $hubSlug))
                ->when($p->external_id, fn ($q, $e) => $q->orWhere('external_id', $e)))
            ->orderBy('id')->first()?->linkTo($p);
    }

    /** Downloads run before the DB transaction so slow hub requests never hold a lock. */
    private function localizeImages(array $data, ?Product $match): array
    {
        $img = $this->localizer = app(HubImageLocalizer::class);
        $slug = $match?->slug ?? $data['slug'];
        if (isset($data['thumbnail_url'])) {
            $data['thumbnail_url'] = $img->localize($data['thumbnail_url'], $slug, 'thumb');
        }
        if (is_array($data['extended'] ?? null)) {
            if (is_array($data['extended']['images'] ?? null)) {
                $data['extended']['images'] = $img->images($data['extended']['images'], $slug);
            }
            foreach ($data['extended'] as $k => $v) {
                if ($k !== 'images') {
                    $data['extended'][$k] = $img->markdownTree($v, $slug);
                }
            }
        }
        if (is_array($data['set_review_data'] ?? null)) {
            $data['set_review_data'] = $img->markdownTree($data['set_review_data'], $slug);
        }

        return $data;
    }

    private function store(array $data, ?Product $existing, array $ignored): ProductResource
    {
        $skipped = [];

        $updateData = [
            'name' => $data['name'],
            'version' => $data['version'],
            'platform' => $data['platform'],
            'market' => $data['market'],
            'price_cents' => $data['price_cents'],
            'sale_price_cents' => $data['sale_price_cents'],
            'hue' => $data['hue'] ?? 0,
            'growth' => $data['growth'] ?? 0,
            'drawdown' => $data['drawdown'] ?? 0,
            'description' => $data['description'] ?? null,
            'features' => $data['features'] ?? [],
            'vendor_url' => $data['vendor_url'] ?? null,
            'myfxbook_link' => $data['myfxbook_link'] ?? null,
            'set_review_data' => $data['set_review_data'] ?? null,
        ];

        // Use array_key_exists so omitting the key leaves the stored value alone;
        // only an explicit null clears it.
        if (array_key_exists('checkout_product_id', $data)) {
            $updateData['checkout_product_id'] = $data['checkout_product_id'];
        }
        if (array_key_exists('checkout_variation_id', $data)) {
            $updateData['checkout_variation_id'] = $data['checkout_variation_id'];
        }

        // Written only when present in the payload (omitted keys keep the stored value).
        foreach (['short_description', 'thumbnail_url', 'meta_title', 'meta_description'] as $key) {
            if (array_key_exists($key, $data)) {
                $updateData[$key] = $data[$key];
            }
        }

        // Per key over the stored value: sent keys replace, omitted keys (and an omitted extended) are kept. Images were handled before localizing.
        if (array_key_exists('extended', $data) || $existing?->extended) {
            $updateData['extended'] = (array_merge($existing?->extended ?? [], $data['extended'] ?? [])) ?: null;
        }

        // The hub only suggests: used when the EA has no SKU yet, and only if valid and free. The editor's value always wins.
        if ($existing?->sku === null && ($sug = strtoupper(trim((string) ($data['sku_suggestion'] ?? '')))) !== '') {
            if (preg_match(Product::skuPattern(), $sug) && ! Product::where('sku', $sug)->exists()) {
                $updateData['sku'] = $sug;
            } else {
                Log::info('product sync: sku_suggestion ignored', ['slug' => $data['slug'], 'suggestion' => $sug]);
            }
        }

        if ($existing) {
            // Slug is editor-owned after the first import.
            if ($existing->slug !== $data['slug']) {
                $skipped[] = 'slug';
            }
            $existing->update($updateData + ($existing->external_id === null ? ['external_id' => $data['external_id'] ?? null] : []));
            $product = $existing;
        } else {
            $product = Product::create($updateData + [
                'slug' => $data['slug'], 'external_id' => $data['external_id'] ?? null, 'status' => Product::DRAFT,
            ]);
        }

        if (! empty($data['categories'])) {
            $categoryIds = collect($data['categories'])->map(function (string $slug) {
                return Category::firstOrCreate(
                    ['slug' => $slug],
                    ['name' => ucwords(str_replace(['-', '_'], ' ', $slug))]
                )->id;
            });

            $product->categories()->sync($categoryIds);
        }

        $this->syncSignals($product, $data);
        $result = TaxonomySync::apply($product, $data);
        $this->attachOrphanSetReview($product, $data['slug']);

        return (new ProductResource($product->load('categories', 'eaCategories', 'currencyPairs')))->additional([
            'skipped_locked' => array_values(array_unique(array_merge($skipped, $result['skipped_locked']))),
            'created_inactive' => $result['created_inactive'],
            'ignored_fields' => $ignored,
        ]);
    }
}
