<?php

namespace App\Filament\Resources\SetReviewResource\Pages;

use App\Filament\Concerns\EditsContentDraft;
use App\Filament\Resources\SetReviewResource;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

class EditSetReviewDraft extends EditsContentDraft
{
    protected static string $resource = SetReviewResource::class;

    protected function draftFields(): array
    {
        return [
            TextInput::make('h1')->label('Page heading (H1)'),
            TextInput::make('focus_keyword')->label('Focus keyword'),
            MarkdownEditor::make('content__seo_introduction')->label('Introduction'),
            MarkdownEditor::make('content__customization_guidance')->label('Customization guidance'),
            MarkdownEditor::make('content__final_verdict')->label('Final verdict'),
            Textarea::make('content__risk_disclaimer')->label('Risk disclaimer')->rows(4),
        ];
    }
}
