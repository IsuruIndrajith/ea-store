<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EaCategoryResource\Pages;
use App\Filament\Resources\EaCategoryResource\RelationManagers;
use App\Models\EaCategory;
use App\Support\ReservedSegments;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class EaCategoryResource extends Resource
{
    protected static ?string $model = EaCategory::class;

    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'EA Categories';

    protected static ?string $modelLabel = 'EA category';

    public static function isAdmin(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function canCreate(): bool
    {
        return self::isAdmin();
    }

    public static function canDelete($record): bool
    {
        return self::isAdmin();
    }

    public static function canDeleteAny(): bool
    {
        return self::isAdmin();
    }

    /** Validation rule: no reserved URL segment (first segment for paths). */
    public static function reservedRule(): Closure
    {
        return fn (): Closure => function (string $attribute, $value, Closure $fail) {
            $first = explode('/', trim((string) $value, '/'))[0];
            if (ReservedSegments::isReserved($first)) {
                $fail("\"{$first}\" is a reserved URL segment (the site itself uses it). Choose a different one.");
            }
        };
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('name')->required()->maxLength(255)->helperText('Shown in menus and on the site.'),
            Select::make('parent_id')->label('Parent')
                ->options(fn (?EaCategory $record) => EaCategory::whereNull('parent_id')
                    ->when($record, fn ($q) => $q->where('id', '!=', $record->id))->orderBy('sort_order')->pluck('name', 'id'))
                ->placeholder('(top level)')->helperText('Only top-level categories can be parents.'),
            TextInput::make('slug')->required()->maxLength(255)->unique(ignoreRecord: true)
                ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')->rules([self::reservedRule()])
                ->disabled(fn () => ! self::isAdmin())->helperText('Admin only. ea-hub matches categories by this slug.'),
            TextInput::make('path')->required()->maxLength(255)->unique(ignoreRecord: true)
                ->rules([self::reservedRule()])
                ->disabled(fn () => ! self::isAdmin())->helperText('Admin only. URL path, e.g. forex-ea/mt5.'),
            TextInput::make('heading')->maxLength(255)->helperText('Page H1. Falls back to the name.'),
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
                Tables\Columns\TextColumn::make('name')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('parent.name')->label('Parent')->placeholder('-'),
                Tables\Columns\TextColumn::make('path')->color('gray'),
                Tables\Columns\TextColumn::make('sort_order')->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\ProductsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEaCategories::route('/'),
            'create' => Pages\CreateEaCategory::route('/create'),
            'edit' => Pages\EditEaCategory::route('/{record}/edit'),
        ];
    }
}
