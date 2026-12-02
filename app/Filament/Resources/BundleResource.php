<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BundleResource\Pages;
use App\Models\Bundle;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class BundleResource extends Resource
{
    protected static ?string $model = Bundle::class;

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    protected static ?string $navigationLabel = 'Memberships & Bundles';

    public static function canCreate(): bool
    {
        return false; // created by ea-hub sync only
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        $ro = fn ($f) => $f->disabled()->dehydrated(false)->helperText('Owned by ea-hub.');

        return $form->schema([
            $ro(TextInput::make('name')),
            $ro(TextInput::make('slug')),
            $ro(TextInput::make('type')),
            Textarea::make('short_description')->rows(3)->columnSpanFull(),
            Textarea::make('long_description')->rows(12)->columnSpanFull()->helperText('Markdown. Editing locks it against ea-hub overwrites.'),
            TextInput::make('image_url')->url()->rule('url:http,https')->maxLength(500)->helperText('Absolute image URL.'),
            TextInput::make('meta_title')->maxLength(255),
            Textarea::make('meta_description')->rows(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('type')->badge(),
            Tables\Columns\IconColumn::make('is_published')->label('Published')->boolean(),
            Tables\Columns\TextColumn::make('locked_fields')->label('Locked')->formatStateUsing(fn ($state) => implode(', ', (array) $state)),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBundles::route('/'),
            'edit' => Pages\EditBundle::route('/{record}/edit'),
        ];
    }
}
