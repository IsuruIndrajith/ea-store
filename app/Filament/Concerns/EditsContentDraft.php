<?php

namespace App\Filament\Concerns;

use App\Models\ContentDraft;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/**
 * Edit page for the pending ContentDraft of a live record. Form field names use "__" for the "." of draft keys.
 * Pages using it must implement draftFields(): list of [key, Field] pairs.
 */
abstract class EditsContentDraft extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithRecord;

    protected static string $view = 'filament.pages.edit-content-draft';

    public ?array $data = [];

    public ?ContentDraft $draft = null;

    /** @return list<Field> components named with "__" for "." */
    abstract protected function draftFields(): array;

    public function mount(int|string $record): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
        $this->record = $this->resolveRecord($record);
        $this->draft = ContentDraft::pendingFor($this->record) ?? abort(404, 'No pending draft.');
        $this->form->fill(collect($this->draft->data)->mapWithKeys(fn ($v, $k) => [self::name($k) => is_scalar($v) ? (string) $v : null])->all());
    }

    public function getTitle(): string
    {
        return 'Edit regenerated draft';
    }

    private static function name(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    /** Common fields (SEO) + the resource's own. Fields with newer generated text get a hint. */
    public function form(Form $form): Form
    {
        $regen = $this->draft?->regenerated_fields ?? [];
        $fields = [
            TextInput::make('meta_title')->label('SEO title')->maxLength(255),
            Textarea::make('meta_description')->label('Meta description')->rows(3),
            TextInput::make('slug_suggestion')->label('Slug suggestion')
                ->helperText('Applied to the live slug only if you change it here. A live product gets a 301 redirect from the old URL.')
                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/'),
            ...$this->draftFields(),
        ];
        foreach ($fields as $f) {
            $key = str_replace('__', '.', $f->getName());
            if (in_array($key, $regen, true)) {
                $f->hint('Regenerated text available (your edit was kept)')->hintColor('warning')
                    ->helperText('New generated text: '.str((string) ($this->draft->generated[$key] ?? ''))->limit(300));
            }
        }

        return $form->schema($fields)->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish_draft')->label('Publish draft')->color('success')->icon('heroicon-o-globe-alt')
                ->visible(fn () => (bool) auth()->user()?->is_admin)
                ->requiresConfirmation()
                ->modalDescription('The draft text replaces the live page content. Locked fields you did not edit here are skipped.')
                ->action(function () {
                    $this->save(false);
                    try {
                        $this->draft->publish();
                    } catch (\DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->body('Your draft changes were saved.')->send();

                        return;
                    }
                    Notification::make()->success()->title('Draft published')->send();
                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record]));
                }),
            Action::make('discard_draft')->label('Discard draft')->color('danger')->icon('heroicon-o-trash')
                ->visible(fn () => (bool) auth()->user()?->is_admin)
                ->requiresConfirmation()
                ->modalDescription('The live page stays as it is.')
                ->action(function () {
                    $this->draft->discard();
                    Notification::make()->success()->title('Draft discarded')->send();
                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record]));
                }),
        ];
    }

    protected function getFormActions(): array
    {
        return [Action::make('save')->label('Save draft')->submit('save')];
    }

    public function save(bool $notify = true): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
        $state = $this->form->getState();
        $data = $this->draft->data ?? [];
        $changed = [];
        foreach ($state as $name => $v) {
            $key = str_replace('__', '.', $name);
            if (! array_key_exists($key, $data) && ($v === null || $v === '')) {
                continue;
            }
            if ((string) ($data[$key] ?? '') !== (string) $v) {
                $data[$key] = $v;
                $changed[] = $key;
            }
        }
        $gen = $this->draft->generated ?? [];
        $this->draft->update([
            'data' => $data,
            'edited_fields' => array_keys(array_filter($data, fn ($v, $k) => ($gen[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH)),
            'regenerated_fields' => array_values(array_diff($this->draft->regenerated_fields ?? [], $changed)),
        ]);
        $notify && Notification::make()->success()->title('Draft saved')->send();
    }
}
