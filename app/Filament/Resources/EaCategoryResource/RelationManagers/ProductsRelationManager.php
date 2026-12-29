<?php

namespace App\Filament\Resources\EaCategoryResource\RelationManagers;

use App\Filament\Resources\EaCategoryResource;
use App\Models\EaCategory;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Best Selling only: which tools are listed, and in which order. */
class ProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'products';

    protected static ?string $title = 'Best selling tools';

    protected static ?string $inverseRelationship = 'eaCategories';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return EaCategoryResource::isAdmin() && $ownerRecord->slug === EaCategory::BEST_SELLING;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->description('The first 5 published tools are shown on the homepage, all of them on /best-selling. Choose them from real sales. Use the arrows button to drag them into order; new tools go last.')
            ->columns([
                Tables\Columns\ImageColumn::make('thumbnail_url')->label('Thumb')->state(fn ($record) => $record->thumbnail_url ? url($record->thumbnail_url) : null)->width(60)->height(45),
                Tables\Columns\TextColumn::make('name')->weight('bold'),
                Tables\Columns\IconColumn::make('is_active')->label('Published')->boolean(),
            ])
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->headerActions([
                Tables\Actions\AttachAction::make()->label('Add tool')->modalHeading('Add tool')->preloadRecordSelect()
                    ->mutateFormDataUsing(fn (array $data) => $data + ['position' => $this->getOwnerRecord()->products()->max('position') + 1])
                    ->recordSelectOptionsQuery(fn ($query) => $query->where('is_active', true)),
            ])
            ->actions([Tables\Actions\DetachAction::make()->label('Remove')]);
    }
}
