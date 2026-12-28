<?php

namespace App\Filament\Concerns;

use App\Models\ContentDraft;
use App\Models\Product;
use App\Models\SetReview;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/** Header actions and the draft-waiting banner for an EditRecord page whose model uses HasPublishWorkflow. */
trait HasWorkflowActions
{
    public function getSubheading(): string|Htmlable|null
    {
        $draft = ContentDraft::pendingFor($this->record);

        return $draft
            ? new HtmlString('<div data-testid="draft-waiting-banner" class="rounded-lg p-3" style="background-color:rgb(var(--warning-50));color:rgb(var(--warning-700));border:1px solid rgb(var(--warning-300))">New ea-hub content is waiting in a draft (received '
                .e($draft->created_at?->timezone('Asia/Colombo')->format('Y-m-d H:i')).' Asia/Colombo, UTC+5:30). <a class="font-semibold underline" href="'
                .e($this->getResource()::getUrl('draft', ['record' => $this->record])).'">Edit draft</a></div>')
            : null;
    }

    /** The unpublished set review of the product on this page. */
    private function waitingSetReview(): ?SetReview
    {
        return $this->record instanceof Product
            ? SetReview::where('product_id', $this->record->id)->where('status', '!=', SetReview::PUBLISHED)->first() : null;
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
            ->action(function (array $data) use ($to, $label, $model) {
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
                if ($this->record instanceof Product) {
                    $this->data['sku'] = $this->record->sku; // may have been filled in while publishing
                }
                Notification::make()->success()->title($label.' done')->send();
                if ($data['with_set_review'] ?? false) {
                    try {
                        $this->waitingSetReview()?->transitionTo(SetReview::PUBLISHED, auth()->user());
                        Notification::make()->success()->title('Settings page published')->send();
                    } catch (\DomainException $e) {
                        Notification::make()->warning()->title('The settings page is not published')->body($e->getMessage())->persistent()->send();
                    }
                }
            });

        return [
            $move('publish', 'Publish', $model::PUBLISHED, 'success', 'heroicon-o-globe-alt')
                ->form(fn () => $this->waitingSetReview() ? [Checkbox::make('with_set_review')->label('Publish the settings page too')->default(true)] : []),
            $move('unpublish', 'Unpublish', $model::DRAFT, 'danger', 'heroicon-o-eye-slash')
                ->visible(fn () => $admin() && $this->record->status === $model::PUBLISHED),
            Action::make('edit_draft')->label('Edit draft')->icon('heroicon-o-pencil-square')->color('warning')
                ->visible(fn () => ContentDraft::pendingFor($this->record) !== null)
                ->url(fn () => $this->getResource()::getUrl('draft', ['record' => $this->record])),
        ];
    }
}
