<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BundleResource\Pages;
use App\Models\Bundle;
use App\Models\Product;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class BundleResource extends Resource
{
    public const MSG_NO_ID = 'Add a bestforextool product ID before publishing.';

    public const MSG_NO_EAS = 'Add at least one EA before publishing.';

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

    public static function eaLabel(Product $p): string
    {
        return $p->name.($p->platform ? " ({$p->platform})" : '');
    }

    /** Warning badges for the table (warning only, never blocking). */
    public static function badges(Bundle $b): array
    {
        $out = [];
        if (empty($b->checkout_product_id)) {
            $out[] = 'No product ID';
        }
        if ((int) $b->products_count === 0) {
            $out[] = 'No EAs';
        } elseif ((int) $b->active_products_count === 0) {
            $out[] = 'All EAs hidden';
        }
        if ($b->skipped_items) {
            $out[] = 'Unknown EAs: '.count($b->skipped_items);
        }

        return $out;
    }

    public static function form(Form $form): Form
    {
        $ro = fn ($f) => $f->disabled()->dehydrated(false)->helperText('Owned by ea-hub.');
        $published = fn (?Bundle $record) => (bool) $record?->is_published;

        return $form->schema([
            $ro(TextInput::make('name')),
            $ro(TextInput::make('slug')),
            $ro(TextInput::make('type')),
            Textarea::make('short_description')->rows(3)->columnSpanFull(),
            Textarea::make('long_description')->rows(12)->columnSpanFull()->helperText('Markdown. Editing locks it against ea-hub overwrites.'),
            TextInput::make('image_url')->url()->rule('url:http,https')->maxLength(500)->helperText('Absolute image URL.'),
            TextInput::make('meta_title')->maxLength(255),
            Textarea::make('meta_description')->rows(2),
            Select::make('robots')->options(['index' => 'Index', 'noindex' => 'Noindex'])->default('index')->required()->selectablePlaceholder(false)
                ->helperText('Noindex removes this page from Google and the sitemap.'),
            FileUpload::make('og_image')->label('Share image')->image()->disk('ea_images')->directory('bundles/og')->visibility('public')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->helperText('1200x630 recommended. Empty = bundle image.'),
            TextInput::make('checkout_product_id')->label('bestforextool product ID')
                ->helperText('The product ID of this bundle/membership on bestforextool.com. In wp-admin go to Products, hover the product and read the ID.')
                ->rule('digits_between:1,20')->required($published)
                ->validationMessages(['required' => self::MSG_NO_ID, 'digits_between' => 'Use digits only (1-20).']),
            TextInput::make('checkout_variation_id')->label('bestforextool variation ID (optional)')
                ->helperText("Only for products with options, such as a 1-month / 1-year membership. Leave empty for simple products. Find it under the product's Variations tab in wp-admin.")
                ->rule('digits_between:1,20')
                ->validationMessages(['digits_between' => 'Use digits only (1-20).']),
            Repeater::make('item_rows')->label('Included EAs')
                ->helperText(fn (?Bundle $record) => 'Pick the EAs that come with this '.($record?->type === 'membership' ? 'membership' : 'bundle').'.')
                ->schema([
                    Select::make('product_id')->label('EA')->required()->distinct()->searchable()
                        ->getSearchResultsUsing(fn (string $search) => Product::where('is_active', true)->where('name', 'like', "%{$search}%")
                            ->orderBy('name')->limit(50)->get()->mapWithKeys(fn ($p) => [$p->id => self::eaLabel($p)])->all())
                        ->getOptionLabelUsing(fn ($value) => ($p = Product::find($value)) ? self::eaLabel($p) : null),
                ])->reorderable()->addActionLabel('Add EA')->columnSpanFull()
                ->required($published)
                ->validationMessages(['required' => self::MSG_NO_EAS]),
            Repeater::make('plans')->label('Plans')
                ->helperText('One row per option the buyer can choose, for example 1 month and 1 year. The first plan is selected by default.')
                ->visible(fn (?Bundle $record) => $record?->type === 'membership')
                ->schema([
                    TextInput::make('label')->label('Plan name')->helperText('Shown to buyers, for example "1 month".')->required()->maxLength(40)->distinct(),
                    TextInput::make('variation_id')->label('bestforextool variation ID')->required()->rule('digits_between:1,20')
                        ->validationMessages(['digits_between' => 'Use digits only (1-20).']),
                    TextInput::make('price')->label('Price (USD, optional)')->numeric()->minValue(0),
                ])->maxItems(6)->reorderable()->columns(3)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount(['products', 'products as active_products_count' => fn ($p) => $p->where('is_active', true)]))
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('type')->badge(),
                Tables\Columns\IconColumn::make('is_published')->label('Published')->boolean(),
                Tables\Columns\TextColumn::make('warnings')->label('Warnings')->badge()->color('warning')
                    ->getStateUsing(fn (Bundle $record) => self::badges($record)),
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
