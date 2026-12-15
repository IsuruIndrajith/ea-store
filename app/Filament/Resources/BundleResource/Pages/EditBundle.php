<?php

namespace App\Filament\Resources\BundleResource\Pages;

use App\Filament\Resources\BundleResource;
use App\Services\CheckoutUrlBuilder;
use Filament\Actions\Action;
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
        $html = '';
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
        // Included EAs: compare the ordered product-ID list.
        $newIds = array_values(array_map('intval', array_column($data['item_rows'] ?? [], 'product_id')));
        unset($data['item_rows']);
        $this->pendingItemIds = $newIds;

        // Plans: compare normalised arrays (price entered in dollars, stored in cents).
        if (array_key_exists('plans', $data)) {
            $plans = collect($data['plans'] ?? [])->map(fn ($p) => [
                'label' => trim($p['label']), 'variation_id' => (string) $p['variation_id'],
                'price_cents' => ($p['price'] ?? '') === '' || $p['price'] === null ? null : (int) round($p['price'] * 100),
            ])->values()->all();
            $data['plans'] = $plans ?: null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->pendingItemIds !== null) {
            $this->record->products()->sync(collect($this->pendingItemIds)->mapWithKeys(fn ($id, $i) => [$id => ['position' => $i]])->all());
        }
    }
}
