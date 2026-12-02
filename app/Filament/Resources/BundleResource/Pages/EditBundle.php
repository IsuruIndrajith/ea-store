<?php

namespace App\Filament\Resources\BundleResource\Pages;

use App\Filament\Resources\BundleResource;
use App\Models\Bundle;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class EditBundle extends EditRecord
{
    protected static string $resource = BundleResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $locked = $this->record->locked_fields ?? [];

        return $locked
            ? new HtmlString('<span data-testid="locked-indicator">Locked (ea-hub will not overwrite): <strong>'
                .e(implode(', ', $locked)).'</strong></span>')
            : null;
    }

    protected function getHeaderActions(): array
    {
        return [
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

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $norm = fn ($v) => trim(str_replace("\r\n", "\n", (string) $v));
        $locked = $this->record->locked_fields ?? [];
        foreach (Bundle::LOCKABLE as $k) {
            if (array_key_exists($k, $data) && $norm($data[$k]) !== $norm($this->record->$k) && ! in_array($k, $locked, true)) {
                $locked[] = $k;
            }
        }
        $data['locked_fields'] = $locked ?: null;

        return $data;
    }
}
