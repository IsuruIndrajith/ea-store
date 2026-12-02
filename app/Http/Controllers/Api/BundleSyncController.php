<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
            'is_published' => ['required', 'boolean'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string'],
            'price_cents' => ['nullable', 'integer', 'min:0'],
            'checkout_product_id' => ['nullable', 'digits_between:1,20'],
            'checkout_variation_id' => ['nullable', 'digits_between:1,20'],
            'items' => ['array'],
            'items.*.ea_slug' => ['required', 'string'],
            'items.*.position' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);

        // Slug is unique per row: a different hub_id owning it is a conflict, not an overwrite.
        $clash = Bundle::where('slug', $data['slug'])->where('hub_id', '!=', $data['hub_id'])->exists();
        abort_if($clash, 422, 'The slug is already used by another bundle.');

        return DB::transaction(function () use ($data) {
            $bundle = Bundle::firstOrNew(['hub_id' => $data['hub_id']]);
            $locked = $bundle->locked_fields ?? [];
            $skippedLocked = [];

            // Absent key = untouched; hub-owned keys always written when present.
            foreach (['type', 'name', 'slug', 'is_published', 'price_cents', 'checkout_product_id', 'checkout_variation_id'] as $k) {
                if (array_key_exists($k, $data)) {
                    $bundle->$k = $data[$k];
                }
            }
            foreach (Bundle::LOCKABLE as $k) {
                if (! array_key_exists($k, $data)) {
                    continue;
                }
                in_array($k, $locked, true) ? $skippedLocked[] = $k : $bundle->$k = $data[$k];
            }
            $bundle->save();

            $slugs = collect($data['items'] ?? [])->pluck('ea_slug')->all();
            $ids = Product::whereIn('slug', $slugs)->pluck('id', 'slug');
            $sync = [];
            $skipped = [];
            foreach ($data['items'] ?? [] as $item) {
                isset($ids[$item['ea_slug']])
                    ? $sync[$ids[$item['ea_slug']]] = ['position' => $item['position']]
                    : $skipped[] = $item['ea_slug'];
            }
            if (array_key_exists('items', $data)) {
                $bundle->products()->sync($sync);
            }

            return response()->json([
                'data' => ['hub_id' => $bundle->hub_id, 'slug' => $bundle->slug, 'type' => $bundle->type,
                    'is_published' => $bundle->is_published, 'locked_fields' => $bundle->locked_fields ?? []],
                'skipped_items' => array_values(array_unique($skipped)),
                'skipped_locked' => $skippedLocked,
            ]);
        });
    }
}
