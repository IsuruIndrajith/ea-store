<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\EditsContentDraft;
use App\Filament\Resources\ProductResource;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Textarea;

class EditProductDraft extends EditsContentDraft
{
    protected static string $resource = ProductResource::class;

    protected function draftFields(): array
    {
        return [
            Textarea::make('short_description')->label('Short description')->rows(4),
            MarkdownEditor::make('extended__description_md')->label('Product description (Markdown)'),
        ];
    }
}
