<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RedirectResource\Pages;
use App\Models\Redirect;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class RedirectResource extends Resource
{
    protected static ?string $model = Redirect::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-right';

    protected static ?string $navigationLabel = 'Redirects';

    // Admin only: a bad redirect can take a live page out of Google.
    public static function canViewAny(): bool
    {
        return EaCategoryResource::isAdmin();
    }

    public static function canCreate(): bool
    {
        return EaCategoryResource::isAdmin();
    }

    public static function canEdit($record): bool
    {
        return EaCategoryResource::isAdmin();
    }

    public static function canDelete($record): bool
    {
        return EaCategoryResource::isAdmin();
    }

    public static function canDeleteAny(): bool
    {
        return EaCategoryResource::isAdmin();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('from_path')->label('Old path')->required()->maxLength(500)->placeholder('/old-ea')
                ->helperText('The moved URL, for example /old-ea. Query strings and trailing slashes are removed. Not allowed: /, /sitemap.xml, /robots.txt, /api, /admin.'),
            TextInput::make('to_path')->label('New path or URL')->required()->maxLength(500)->placeholder('/product/hedgehog-mt5')
                ->helperText('A path starting with / or a full https URL on this site. A redirect to itself or a loop is rejected.'),
            Select::make('status_code')->label('Type')->options([301 => '301 permanent (use for moved pages)', 302 => '302 temporary'])
                ->default(301)->required()->selectablePlaceholder(false),
            Toggle::make('is_active')->label('Active')->default(true)->helperText('Turn off to stop redirecting (the old URL returns 404).'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('from_path')->label('Old path')->searchable(),
                Tables\Columns\TextColumn::make('to_path')->label('New')->searchable(),
                Tables\Columns\TextColumn::make('status_code')->label('Type'),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRedirects::route('/'),
            'create' => Pages\CreateRedirect::route('/create'),
            'edit' => Pages\EditRedirect::route('/{record}/edit'),
        ];
    }
}
