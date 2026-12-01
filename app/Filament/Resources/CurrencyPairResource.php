<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CurrencyPairResource\Pages;
use App\Models\CurrencyPair;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CurrencyPairResource extends Resource
{
    protected static ?string $model = CurrencyPair::class;

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $navigationLabel = 'Currency Pairs';

    protected static ?string $modelLabel = 'currency pair';

    public static function canCreate(): bool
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
            TextInput::make('symbol')->required()->maxLength(20)->unique(ignoreRecord: true)->helperText('Shown on the site, e.g. EURUSD.'),
            TextInput::make('slug')->required()->maxLength(255)->unique(ignoreRecord: true)
                ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')->rules([EaCategoryResource::reservedRule()])
                ->disabled(fn () => ! EaCategoryResource::isAdmin())->helperText('Admin only. ea-hub matches pairs by this slug.'),
            TextInput::make('heading')->maxLength(255)->helperText('Page H1. Falls back to the symbol.'),
            Textarea::make('intro')->rows(4)->columnSpanFull(),
            TextInput::make('meta_title')->maxLength(255),
            Textarea::make('meta_description')->rows(2),
            TextInput::make('sort_order')->numeric()->integer()->minValue(0)->default(0)->required(),
            Toggle::make('is_active')->label('Active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('symbol')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('slug')->color('gray'),
                Tables\Columns\TextColumn::make('sort_order')->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCurrencyPairs::route('/'),
            'create' => Pages\CreateCurrencyPair::route('/create'),
            'edit' => Pages\EditCurrencyPair::route('/{record}/edit'),
        ];
    }
}
