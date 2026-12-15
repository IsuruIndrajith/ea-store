<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class BundleSyncController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hub_id' => ['required', 'integer', 'min:1'],
            'type' => ['required', 'in:membership,bundle'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'short_description' => ['nullable', 'string'],
            'long_description' => ['nullable', 'string'],
            'image_url' => ['nullable', 'url:http,https', 'max:500'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'price_cents' => ['nullable', 'integer', 'min:0'],
            'checkout_product_id' => ['nullable', 'digits_between:1,20'],
            'checkout_variation_id' => ['nullable', 'digits_between:1,20'],
            'plans' => ['nullable', 'array', 'max:6'],
            'plans.*.label' => ['required', 'string', 'max:40', 'distinct'],
            'plans.*.variation_id' => ['required', 'digits_between:1,20'],
            'plans.*.price_cents' => ['nullable', 'integer', 'min:0'],
            'items' => ['array'],
            'items.*.ea_slug' => ['required', 'string'],
            'items.*.position' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);

        // The import token can never change visibility: dropped and logged, like the product sync.
        $ignored = array_values(array_intersect(['is_published', 'status', 'published_at'], array_keys($request->all())));
        if ($ignored) {
            Log::warning('bundle sync: ignored publish fields', ['hub_id' => $data['hub_id'], 'keys' => $ignored]);
        }

        if ($data['type'] === 'bundle' && ! empty($data['plans'])) {
            throw ValidationException::withMessages(['plans' => 'Plans are only allowed for memberships.']);
        }

        // Slug is unique per row: a different hub_id owning it is a conflict, not an overwrite.
        $clash = Bundle::where('slug', $data['slug'])->where('hub_id', '!=', $data['hub_id'])->exists();
        abort_if($clash, 422, 'The slug is already used by another bundle.');

        return DB::transaction(function () use ($data) {
            $bundle = Bundle::firstOrNew(['hub_id' => $data['hub_id']]);
            $bundle->exists || $bundle->is_published = false; // new records land unpublished; existing keep the store value

            // Absent key = untouched (e.g. image_url when the hub has none); keys present always win.
            foreach (['type', 'name', 'slug', 'price_cents'] as $k) {
                if (array_key_exists($k, $data)) {
                    $bundle->$k = $data[$k];
                }
            }
            foreach (Bundle::LOCKABLE as $k) {
                if (! array_key_exists($k, $data)) {
                    continue;
                }
                // Editor image wins over the hub image on resync, like product extended.images.
                if ($k === 'image_url' && filled($bundle->image_url)) {
                    continue;
                }
                if ($k !== 'items') {
                    $bundle->$k = $k === 'plans' ? array_map(fn ($p) => [
                        'label' => $p['label'], 'variation_id' => (string) $p['variation_id'], 'price_cents' => $p['price_cents'] ?? null,
                    ], $data['plans'] ?? []) ?: null : $data[$k];
                }
            }

            $slugs = collect($data['items'] ?? [])->pluck('ea_slug')->all();
            $ids = Product::whereIn('slug', $slugs)->pluck('id', 'slug');
            $sync = [];
            $skipped = [];
            foreach ($data['items'] ?? [] as $item) {
                isset($ids[$item['ea_slug']])
                    ? $sync[$ids[$item['ea_slug']]] = ['position' => $item['position']]
                    : $skipped[] = $item['ea_slug'];
            }
            $applyItems = array_key_exists('items', $data);
            if ($applyItems) {
                $bundle->skipped_items = array_values(array_unique($skipped));
                if ($skipped) {
                    Log::warning('bundle sync: unknown EAs', ['hub_id' => $bundle->hub_id, 'slugs' => $bundle->skipped_items]);
                }
            }
            $bundle->save();
            if ($applyItems) {
                $bundle->products()->sync($sync);
            }

            return response()->json([
                'data' => ['hub_id' => $bundle->hub_id, 'slug' => $bundle->slug, 'type' => $bundle->type,
                    'is_published' => $bundle->is_published, 'locked_fields' => $bundle->locked_fields ?? []],
                'skipped_items' => $applyItems ? array_values(array_unique($skipped)) : [],
                'skipped_locked' => [], // kept for ea-hub; locks no longer exist
            ]);
        });
    }
}
