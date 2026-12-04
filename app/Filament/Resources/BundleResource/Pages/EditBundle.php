<?php

namespace App\Filament\Resources\BundleResource\Pages;

use App\Filament\Resources\BundleResource;
use App\Models\Bundle;
use App\Services\CheckoutUrlBuilder;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class EditBundle extends EditRecord
{
    protected static string $resource = BundleResource::class;

    private ?array $pendingItemIds = null;

    public function getSubheading(): string|Htmlable|null
    {
        $locked = $this->record->locked_fields ?? [];
        $html = $locked
            ? '<span data-testid="locked-indicator">Locked (ea-hub will not overwrite): <strong>'.e(implode(', ', $locked)).'</strong></span>'
            : '';
        if ($this->record->skipped_items) {
            $html .= '<div data-testid="unknown-eas">Unknown EAs (not in the store, skipped on last sync): <strong>'
                .e(implode(', ', $this->record->skipped_items)).'</strong></div>';
        }

        return $html ? new HtmlString($html) : null;
    }

    public function testUrl(): ?string
    {
        $b = $this->record;

        return app(CheckoutUrlBuilder::class)->build($b->checkout_product_id, $b->defaultVariationId(), $b->slug, $b->type.'_page');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test_checkout')
                ->label('Test checkout link')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn () => $this->testUrl())
                ->openUrlInNewTab()
                ->visible(fn () => $this->testUrl() !== null),
            Action::make('publish')
                ->label('Publish')->color('success')->icon('heroicon-o-globe-alt')
                ->visible(fn () => (bool) auth()->user()?->is_admin && ! $this->record->is_published)
                ->requiresConfirmation()
                ->action(function () {
                    // Save first so the guard sees what the admin sees (the form already requires these once published).
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    $this->record->refresh();
                    $error = empty($this->record->checkout_product_id) ? BundleResource::MSG_NO_ID
                        : ($this->record->products()->count() === 0 ? BundleResource::MSG_NO_EAS : null);
                    if ($error) {
                        Notification::make()->danger()->title('Cannot publish. '.$error)->body('Your changes were saved.')->send();

                        return;
                    }
                    $this->record->setPublished(true, auth()->user());
                    Notification::make()->success()->title('Published')->send();
                }),
            Action::make('unpublish')
                ->label('Unpublish')->color('danger')->icon('heroicon-o-eye-slash')
                ->visible(fn () => (bool) auth()->user()?->is_admin && $this->record->is_published)
                ->requiresConfirmation()
                ->action(function () {
                    $this->record->setPublished(false, auth()->user());
                    Notification::make()->success()->title('Unpublished')->send();
                }),
            Action::make('release')
                ->label('Release to ea-hub')
                ->icon('heroicon-o-lock-open')
                ->color('warning')
                ->visible(fn () => ! empty($this->record->locked_fields))
                ->requiresConfirmation()
                ->modalDescription('The selected fields will be overwritten by ea-hub on its next publish.')
                ->form([
                    CheckboxList::make('keys')->label('Locked fields to release')->required()
                        ->options(fn () => collect($this->record->locked_fields ?? [])->mapWithKeys(fn ($k) => [$k => $k])->all()),
                ])
                ->action(function (array $data) {
                    $left = array_values(array_diff($this->record->locked_fields ?? [], $data['keys']));
                    $this->record->update(['locked_fields' => $left ?: null]);
                    $this->record->refresh();
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['item_rows'] = $this->record->products->map(fn ($p) => ['product_id' => $p->id])->values()->all();
        $data['plans'] = collect($this->record->plans ?? [])->map(fn ($p) => [
            'label' => $p['label'], 'variation_id' => $p['variation_id'],
            'price' => ($p['price_cents'] ?? null) === null ? null : $p['price_cents'] / 100,
        ])->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $norm = fn ($v) => trim(str_replace("\r\n", "\n", (string) $v));
        $locked = $this->record->locked_fields ?? [];
        $lock = function (string $k) use (&$locked) {
            in_array($k, $locked, true) || $locked[] = $k;
        };
        foreach (array_diff(Bundle::LOCKABLE, ['items', 'plans']) as $k) {
            if (array_key_exists($k, $data) && $norm($data[$k]) !== $norm($this->record->$k)) {
                $lock($k);
            }
        }

        // Included EAs: compare the ordered product-ID list.
        $newIds = array_values(array_map('intval', array_column($data['item_rows'] ?? [], 'product_id')));
        $oldIds = $this->record->products->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
        unset($data['item_rows']);
        $this->pendingItemIds = $newIds;
        if ($newIds !== $oldIds) {
            $lock('items');
        }

        // Plans: compare normalised arrays (price entered in dollars, stored in cents).
        if (array_key_exists('plans', $data)) {
            $plans = collect($data['plans'] ?? [])->map(fn ($p) => [
                'label' => trim($p['label']), 'variation_id' => (string) $p['variation_id'],
                'price_cents' => ($p['price'] ?? '') === '' || $p['price'] === null ? null : (int) round($p['price'] * 100),
            ])->values()->all();
            if ($plans !== ($this->record->plans ?? [])) {
                $lock('plans');
            }
            $data['plans'] = $plans ?: null;
        }
        $data['locked_fields'] = $locked ?: null;

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->pendingItemIds !== null) {
            $this->record->products()->sync(collect($this->pendingItemIds)->mapWithKeys(fn ($id, $i) => [$id => ['position' => $i]])->all());
        }
    }
}
