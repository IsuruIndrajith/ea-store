<?php

namespace App\Filament\Concerns;

use App\Models\ContentDraft;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

/**
 * For a subclass of an Edit page: the same form, filled from the pending draft (live row + draft data), saving into the draft.
 * Subclasses must also override afterSave() to a no-op (taxonomy is never written from a draft).
 */
trait EditsContentDraft
{
    #[Locked]
    public ?ContentDraft $draft = null;

    public function mount(int|string $record): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
        $live = $this->resolveRecord($record);
        $this->draft = ContentDraft::pendingFor($live) ?? abort(404, 'No pending draft.');
        $this->record = $this->draft->shadow();
        $this->fillForm();
    }

    /** Every Livewire request: Livewire restores the live row, the form must keep working on the draft copy. */
    public function hydrate(): void
    {
        $this->draft && $this->record = $this->draft->shadow();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Edit regenerated draft';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $regen = $this->draft?->regenerated_fields ?? [];

        return new HtmlString('The live page stays unchanged until you publish this draft. Slug shows the slug suggestion; EA ID, checkout IDs, categories and pairs are not part of a draft.'
            .($regen ? ' <strong data-testid="regenerated-hint">Regenerated text available (your edit was kept): '.e(implode(', ', $regen)).'</strong>' : ''));
    }

    protected function getHeaderActions(): array
    {
        $admin = fn () => (bool) auth()->user()?->is_admin;

        return [
            Action::make('publish_draft')->label('Publish draft')->color('success')->icon('heroicon-o-globe-alt')
                ->visible($admin)->requiresConfirmation()
                ->modalDescription('The draft replaces the live page content. Locked fields you did not edit here are skipped.')
                ->action(function () {
                    abort_unless(auth()->user()?->is_admin, 403);
                    $this->save(false, false);
                    $this->draft->refresh();
                    try {
                        $this->draft->publish();
                    } catch (\DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->body('Your draft changes were saved.')->send();

                        return;
                    }
                    Notification::make()->success()->title('Draft published')->send();
                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->draft->draftable]));
                }),
            Action::make('discard_draft')->label('Discard draft')->color('danger')->icon('heroicon-o-trash')
                ->visible($admin)->requiresConfirmation()->modalDescription('The live page stays as it is.')
                ->action(function () {
                    abort_unless(auth()->user()?->is_admin, 403);
                    $this->draft->discard();
                    Notification::make()->success()->title('Draft discarded')->send();
                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->draft->draftable]));
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(auth()->user()?->is_admin, 403);
        $this->draft->saveFromForm($data);

        return $record;
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }
}
