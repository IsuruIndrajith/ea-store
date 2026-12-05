<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\HasWorkflowActions;
use App\Filament\Resources\ProductResource;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Storage;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /** @var array{cats: list<int>, pairs: list<int>}|null */
    private ?array $taxonomyToSave = null;

    /** @var list<array> stored gallery rows whose file is not on the ea_images disk */
    private array $hiddenImages = [];

    use HasWorkflowActions;

    protected function getHeaderActions(): array
    {
        $admin = fn () => (bool) auth()->user()?->is_admin;

        return [
            ...$this->workflowActions(),
            Action::make('change_sku')
                ->label('Change EA ID')->icon('heroicon-o-identification')->color('danger')
                ->visible(fn () => $admin() && $this->record->skuLocked())
                ->requiresConfirmation()
                ->modalDescription('This EA is public. Changing its EA ID changes what visitors and search data show. The change is logged.')
                ->form(fn () => [
                    TextInput::make('sku')->label('New EA ID')->required()->placeholder(Product::formatSku(1))
                        ->rule(fn () => Product::skuRule($this->record->id))
                        ->helperText('Format '.Product::formatSku(1).'.'),
                ])
                ->action(function (array $data) {
                    $this->record->changeSku($data['sku'], auth()->user());
                    $this->record->refresh();
                    $this->fillForm();
                    Notification::make()->success()->title('EA ID changed')->send();
                }),
            $this->releaseAction(),
        ];
    }

    /** Taxonomy ids the tab can show (active options only): [category ids, pair ids]. */
    private function shownIds(): array
    {
        $cats = collect(ProductResource::taxonomyGroups())->flatMap(fn ($g) => array_keys($g[1]))->all();

        return [$cats, array_keys(ProductResource::pairOptions())];
    }

    protected function afterSave(): void
    {
        if ($this->taxonomyToSave) {
            $this->record->eaCategories()->sync($this->taxonomyToSave['cats']);
            $this->record->currencyPairs()->sync($this->taxonomyToSave['pairs']);
            $this->taxonomyToSave = null;
        }
    }

    // ─── Flatten JSON columns into virtual form fields ────────────────────────

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $ext = $data['extended'] ?? [];
        $sr = $data['set_review_data'] ?? [];

        // Categories and pairs tab
        $have = $this->record->eaCategories()->pluck('ea_categories.id')->all();
        foreach (ProductResource::taxonomyGroups() as $key => [, $options]) {
            $data['ea_cat_groups'][$key] = array_values(array_intersect($have, array_keys($options)));
        }
        $data['currency_pair_ids'] = array_values(array_intersect(
            $this->record->currencyPairs()->pluck('currency_pairs.id')->all(),
            $this->shownIds()[1],
        ));

        // Short Description tab — prefer top-level column, fall back to extended
        $data['short_description'] = $data['short_description']
            ?? $ext['short_description']
            ?? '';

        // Description tab
        $data['description_md'] = $ext['description_md'] ?? '';

        // Thumbnail tab — derive virtual field from stored URL
        // FileUpload expects just the filename relative to the disk directory
        if (! empty($data['thumbnail_url'])) {
            // Strip leading /images/eas/ to get disk-relative path, then get just filename
            $relative = ltrim($data['thumbnail_url'], '/');
            $relative = preg_replace('#^images/eas/#', '', $relative);
            $data['thumbnail_file'] = $relative;
        }

        // Gallery tab — map extended.images[] to repeater rows
        $data['gallery_images'] = collect($ext['images'] ?? [])
            ->map(function (array $img) {
                // Strip /images/eas/ prefix to get disk-relative path
                $relative = preg_replace('#^/images/eas/#', '', $img['url'] ?? '');

                return [
                    'file' => $relative,
                    'alt_text' => $img['alt_text'] ?? '',
                    'section' => $img['section'] ?? 'overview',
                ];
            })
            ->values()
            ->all();

        // Set Review tab
        $data['sr_seo_introduction'] = is_string($sr['seo_introduction'] ?? null) ? $sr['seo_introduction'] : '';
        $data['sr_customization_guidance'] = is_string($sr['customization_guidance'] ?? null) ? $sr['customization_guidance'] : '';
        $data['sr_final_verdict'] = is_string($sr['final_verdict'] ?? null) ? $sr['final_verdict'] : '';

        return $data;
    }

    // ─── Pack virtual form fields back into JSON columns ─────────────────────

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // ── Locks: add a key only when its value really changed vs the stored one ──
        $locked = $this->record->locked_fields ?? [];
        $stored = $this->record->extended ?? [];
        $norm = fn ($v) => trim(str_replace("\r\n", "\n", (string) $v));
        $lock = function (string $key, bool $changed) use (&$locked) {
            if ($changed && ! in_array($key, $locked, true)) {
                $locked[] = $key;
            }
        };

        // Only compare what the tab shows; ids it cannot show (inactive rows) are kept as they are.
        [$shownCats, $shownPairs] = $this->shownIds();
        $ids = fn ($v) => collect($v)->flatten()->map(fn ($i) => (int) $i)->unique()->sort()->values()->all();
        $newCats = $ids($data['ea_cat_groups'] ?? []);
        $newPairs = $ids($data['currency_pair_ids'] ?? []);
        $haveCats = $this->record->eaCategories()->pluck('ea_categories.id')->all();
        $havePairs = $this->record->currencyPairs()->pluck('currency_pairs.id')->all();
        $lock('ea_categories', $newCats !== $ids(array_intersect($haveCats, $shownCats)));
        $lock('currency_pairs', $newPairs !== $ids(array_intersect($havePairs, $shownPairs)));
        $this->taxonomyToSave = [
            'cats' => array_values(array_unique([...array_diff($haveCats, $shownCats), ...$newCats])),
            'pairs' => array_values(array_unique([...array_diff($havePairs, $shownPairs), ...$newPairs])),
        ];
        unset($data['ea_cat_groups'], $data['currency_pair_ids']);

        $lock('slug', ($data['slug'] ?? $this->record->slug) !== $this->record->slug);
        $lock('short_description', $norm($data['short_description'] ?? '') !== $norm($this->record->short_description ?? $stored['short_description'] ?? ''));
        $lock('meta_title', $norm($data['meta_title'] ?? '') !== $norm($this->record->meta_title));
        $lock('meta_description', $norm($data['meta_description'] ?? '') !== $norm($this->record->meta_description));
        $lock('extended.description_md', $norm($data['description_md'] ?? '') !== $norm($stored['description_md'] ?? ''));

        $rows = fn ($list) => collect($list)
            ->map(fn ($r) => [$r['file'] ?? '', (string) ($r['alt_text'] ?? ''), $r['section'] ?? 'overview'])
            ->filter(fn ($r) => $r[0] !== '')->values()->all();
        $storedRows = collect($stored['images'] ?? [])->map(fn ($i) => [
            'file' => preg_replace('#^/images/eas/#', '', $i['url'] ?? ''),
            'alt_text' => $i['alt_text'] ?? '',
            'section' => $i['section'] ?? 'overview',
        ]);
        // FileUpload only hydrates files present on the ea_images disk; hub-hosted rows are invisible to the form,
        // so compare against the visible stored rows only and carry the invisible ones over untouched.
        $disk = Storage::disk('ea_images');
        $onDisk = fn (array $r) => $r[0] !== '' && $disk->exists($r[0]);
        $visibleStored = collect($rows($storedRows))->filter($onDisk)->values()->all();
        $this->hiddenImages = collect($stored['images'] ?? [])
            ->filter(fn ($i) => ! $onDisk([preg_replace('#^/images/eas/#', '', $i['url'] ?? '')]))->values()->all();
        $galleryChanged = $rows($data['gallery_images'] ?? []) !== $visibleStored;
        $lock('extended.images', $galleryChanged);

        if ($thumb = $data['thumbnail_file'] ?? null) {
            $lock('thumbnail_url', ltrim($thumb, '/') !== preg_replace('#^images/eas/#', '', ltrim((string) $this->record->thumbnail_url, '/')));
        }
        $data['locked_fields'] = $locked ?: null;

        // ── Short Description ─────────────────────────────────────────────────
        // Write to both the top-level column and extended, so the API always finds it.
        $ext = $this->record->extended ?? [];
        $ext['short_description'] = $data['short_description'] ?? null;
        $data['extended'] = $ext;
        // top-level column is handled by Filament automatically (it's a real column)

        // ── Description ──────────────────────────────────────────────────────
        $ext['description_md'] = $data['description_md'] ?? $ext['description_md'] ?? null;
        $data['extended'] = $ext;

        // ── Thumbnail ────────────────────────────────────────────────────────
        $thumbFile = $data['thumbnail_file'] ?? null;
        if ($thumbFile) {
            // Filament stores the disk-relative path; prepend /images/eas/ for the URL
            $data['thumbnail_url'] = '/images/eas/'.ltrim($thumbFile, '/');
        }

        // ── Gallery ──────────────────────────────────────────────────────────
        $galleryRows = $data['gallery_images'] ?? [];
        $images = collect($galleryRows)
            ->filter(fn ($row) => ! empty($row['file']))
            ->map(function (array $row) {
                $url = '/images/eas/'.ltrim($row['file'], '/');

                return [
                    'url' => $url,
                    'alt_text' => $row['alt_text'] ?? '',
                    'caption' => $row['alt_text'] ?? '',
                    'section' => $row['section'] ?? 'overview',
                ];
            })
            ->values()
            ->all();

        $ext = $data['extended'];
        $ext['images'] = $images;
        if ($this->hiddenImages) {
            $ext['images'] = $galleryChanged
                ? [...$images, ...array_filter($this->hiddenImages, fn ($h) => ! in_array($h['url'] ?? '', array_column($images, 'url'), true))]
                : $stored['images'];
        }
        $data['extended'] = $ext;

        // ── Set Review ───────────────────────────────────────────────────────
        $sr = $this->record->set_review_data ?? [];
        if (isset($data['sr_seo_introduction'])) {
            $sr['seo_introduction'] = $data['sr_seo_introduction'];
        }
        if (isset($data['sr_customization_guidance'])) {
            $sr['customization_guidance'] = $data['sr_customization_guidance'];
        }
        if (isset($data['sr_final_verdict'])) {
            $sr['final_verdict'] = $data['sr_final_verdict'];
        }
        $data['set_review_data'] = $sr ?: null;

        // Remove virtual fields — not real columns (short_description IS a real column, keep it)
        unset($data['description_md'], $data['thumbnail_file'], $data['gallery_images'],
            $data['sr_seo_introduction'], $data['sr_customization_guidance'], $data['sr_final_verdict']);

        return $data;
    }
}
