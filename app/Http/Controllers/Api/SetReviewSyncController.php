<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SetReviewResource;
use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use App\Services\HubImageLocalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SetReviewSyncController extends Controller
{
    public function __invoke(Request $request): SetReviewResource|JsonResponse
    {
        set_time_limit(120);

        $data = $request->validate([
            'product_slug' => ['required', 'string', 'max:255'],
            'external_id' => ['required', 'string', 'max:191'],
            'slug' => ['nullable', 'string', 'max:255'],
            'h1' => ['nullable', 'string', 'max:255'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'focus_keyword' => ['nullable', 'string', 'max:255'],
            'thumbnail_url' => ['nullable', 'string', 'max:500'],
            'content' => ['nullable', 'array'],
        ]);

        // The import token can never change visibility: dropped, logged and returned.
        $ignored = array_values(array_intersect(['is_published', 'status', 'published_at'], array_keys($request->all())));
        if ($ignored) {
            Log::warning('set review sync: ignored publish fields', ['external_id' => $data['external_id'], 'keys' => $ignored]);
        }

        // external_id survives a store slug rename; the hub slug is never used to find the product.
        $product = Product::where('external_id', $data['external_id'])->first();
        if (! $product) {
            return response()->json(['message' => 'Product not found in Top10EA. Send the product page first.'], 422);
        }

        $setReview = SetReview::where('external_id', $data['external_id'])->first()
            ?? SetReview::where('product_id', $product->id)->first()
            // legacy rows (before external_id) are matched by the slug the hub sent, or the product's own
            ?? SetReview::whereNull('external_id')->whereNull('product_id')->whereIn('product_slug', [$data['product_slug'], $product->slug])->first();
        if ($setReview && $setReview->external_id !== null && $setReview->external_id !== $data['external_id']) {
            return response()->json(['message' => "This product's set review belongs to another ea-hub EA ({$setReview->external_id}). Nothing was changed."], 422);
        }

        // content.editor_images is editor-owned: whatever the hub sends is ignored on both paths.
        if (is_array($data['content'] ?? null)) {
            unset($data['content']['editor_images']);
        }

        // content.images is editor-owned once the draft row holds some: the hub's gallery is dropped (initial gallery only).
        $storedEditorImages = $setReview?->content['editor_images'] ?? null;
        $storedImages = $setReview?->status !== SetReview::PUBLISHED ? ($setReview?->content['images'] ?? []) : [];
        if (($storedImages || $storedEditorImages) && is_array($data['content'] ?? null)) {
            unset($data['content']['images']);
        }

        // Hub image URLs are copied to the store before either path (live draft row or pending ContentDraft) sees the data.
        $loc = app(HubImageLocalizer::class);
        if (is_array($data['content'] ?? null)) {
            foreach ($data['content'] as $k => $v) {
                $data['content'][$k] = $k === 'images' && is_array($v) ? $loc->images($v, $product->slug) : $loc->markdownTree($v, $product->slug);
            }
        }

        // Published: the live row is never touched (identity link only); content waits as a pending draft. In review counts as draft.
        if ($setReview && $setReview->status === SetReview::PUBLISHED) {
            $setReview->external_id ??= $data['external_id'];
            $setReview->isDirty() && $setReview->save();
            $draft = ContentDraft::receive($setReview, $data['external_id'], $data);

            return response()->json(['pending_draft' => true, 'draft_id' => $draft->id, 'data' => ['id' => $setReview->id], 'ignored_fields' => $ignored]);
        }

        $setReview ??= new SetReview(['status' => SetReview::DRAFT, 'slug' => $data['slug'] ?? Str::slug($data['product_slug'].'-settings-guide')]);
        $skipped = [];
        $update = ['external_id' => $data['external_id'], 'product_id' => $product->id, 'product_slug' => $product->slug];

        // Written only when present in the payload. The slug is store-owned after create.
        foreach (['h1', 'meta_title', 'meta_description', 'focus_keyword', 'thumbnail_url'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $update[$key] = $data[$key];
        }
        if ($setReview->exists && array_key_exists('slug', $data) && $data['slug'] !== $setReview->slug) {
            $skipped[] = 'slug';
        }

        if (array_key_exists('content', $data)) {
            $update['content'] = (($data['content'] ?? []) + ($storedImages ? ['images' => $storedImages] : []) + ($storedEditorImages !== null ? ['editor_images' => $storedEditorImages] : [])) ?: null;
        }

        $setReview->fill($update)->save();

        return (new SetReviewResource($setReview))->additional(['skipped_locked' => array_values(array_unique($skipped)), 'ignored_fields' => $ignored]);
    }
}
