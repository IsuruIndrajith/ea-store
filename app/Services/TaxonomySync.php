<?php

namespace App\Services;

use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use App\Support\ReservedSegments;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Applies ea_categories / currency_pairs slug lists to a product, honouring locked_fields. */
class TaxonomySync
{
    public const RULES = [
        'ea_categories' => ['sometimes', 'array', 'max:100'],
        'ea_categories.*' => ['string', 'max:100', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
        'currency_pairs' => ['sometimes', 'array', 'max:100'],
        'currency_pairs.*' => ['string', 'max:100', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
    ];

    /** Rejects group slugs and slugs that could not be created; call BEFORE writing anything. */
    public static function validate(array $data): void
    {
        $errors = [];
        foreach (array_values($data['ea_categories'] ?? []) as $i => $slug) {
            $row = EaCategory::where('slug', $slug)->first();
            if ($row ? $row->children()->exists() : ReservedSegments::isReserved($slug)) {
                $errors["ea_categories.$i"] = $row
                    ? "The selected ea_categories.$i is a group, not an assignable category."
                    : "The slug \"$slug\" is a reserved URL segment.";
            }
        }
        foreach (array_values($data['currency_pairs'] ?? []) as $i => $slug) {
            if (! CurrencyPair::where('slug', $slug)->exists() && ReservedSegments::isReserved($slug)) {
                $errors["currency_pairs.$i"] = "The slug \"$slug\" is a reserved URL segment.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array{skipped_locked: list<string>, created_inactive: list<array<string, mixed>>} */
    public static function apply(Product $product, array $data, array $locked): array
    {
        $skipped = [];
        $created = [];

        if (array_key_exists('ea_categories', $data)) {
            if (in_array('ea_categories', $locked, true)) {
                $skipped[] = 'ea_categories';
            } else {
                $ids = collect($data['ea_categories'])->unique()->map(function (string $slug) use (&$created) {
                    $row = EaCategory::firstOrCreate(['slug' => $slug], [
                        'path' => $slug, 'name' => Str::headline($slug), 'is_active' => false,
                    ]);
                    if ($row->wasRecentlyCreated) {
                        $created[] = ['type' => 'ea_category', 'slug' => $row->slug, 'path' => $row->path, 'name' => $row->name, 'is_active' => false];
                    }

                    return $row->id;
                });
                $product->eaCategories()->sync($ids->all());
            }
        }

        if (array_key_exists('currency_pairs', $data)) {
            if (in_array('currency_pairs', $locked, true)) {
                $skipped[] = 'currency_pairs';
            } else {
                $ids = collect($data['currency_pairs'])->unique()->map(function (string $slug) use (&$created) {
                    $row = CurrencyPair::firstOrCreate(['slug' => $slug], [
                        'symbol' => strtoupper($slug), 'is_active' => false,
                    ]);
                    if ($row->wasRecentlyCreated) {
                        $created[] = ['type' => 'currency_pair', 'slug' => $row->slug, 'symbol' => $row->symbol, 'name' => $row->symbol, 'is_active' => false];
                    }

                    return $row->id;
                });
                $product->currencyPairs()->sync($ids->all());
            }
        }

        return ['skipped_locked' => $skipped, 'created_inactive' => $created];
    }
}
