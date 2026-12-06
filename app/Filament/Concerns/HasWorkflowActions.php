<?php

namespace App\Filament\Concerns;

use App\Models\ContentDraft;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/** Header actions and lock indicator for an EditRecord page whose model uses HasPublishWorkflow and has locked_fields. */
trait HasWorkflowActions
{
    public function getSubheading(): string|Htmlable|null
    {
        $locked = $this->record->locked_fields ?? [];

        return $locked
            ? new HtmlString('<span data-testid="locked-indicator">Locked (ea-hub will not overwrite): <strong>'
                .e(implode(', ', $locked)).'</strong></span>')
            : null;
    }

    /** @return list<Action> Publish, Unpublish (in_review is legacy and shown as Draft), and the pending-draft link. */
    protected function workflowActions(): array
    {
        $model = $this->record::class;
        $admin = fn () => (bool) auth()->user()?->is_admin;
        $move = fn (string $name, string $label, string $to, string $color, string $icon) => Action::make($name)
            ->label($label)->color($color)->icon($icon)
            ->visible(fn () => $admin() && in_array($to, $model::TRANSITIONS[$this->record->status] ?? [], true))
            ->requiresConfirmation()
            ->action(function () use ($to, $label, $model) {
                try {
                    // The gate must see what the admin sees: validate and save the form first (a validation error stops here).
                    if ($to === $model::PUBLISHED) {
                        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    }
                    $this->record->transitionTo($to, auth()->user());
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())
                        ->body($to === $model::PUBLISHED ? 'Your changes were saved.' : null)->send();

                    return;
                }
                $this->record->refresh();
                Notification::make()->success()->title($label.' done')->send();
            });

        return [
            $move('publish', 'Publish', $model::PUBLISHED, 'success', 'heroicon-o-globe-alt'),
            $move('unpublish', 'Unpublish', $model::DRAFT, 'danger', 'heroicon-o-eye-slash')
                ->visible(fn () => $admin() && $this->record->status === $model::PUBLISHED),
            Action::make('edit_draft')->label('Edit draft')->icon('heroicon-o-pencil-square')->color('warning')
                ->visible(fn () => ContentDraft::pendingFor($this->record) !== null)
                ->url(fn () => $this->getResource()::getUrl('draft', ['record' => $this->record])),
        ];
    }

    protected function releaseAction(): Action
    {
        return Action::make('release')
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
            });
    }
}
