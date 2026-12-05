<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Models\CurrencyPair;
use App\Models\EaCategory;
use App\Models\Product;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'EA Content';

    protected static ?string $modelLabel = 'EA';

    /** Only admins use this backend: every edit and status change requires the admin role. */
    public static function canEdit($record): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    /** Leaf-category checkbox groups: key (parent id or 'other') => [label, [id => name]]. Active rows, sort_order. */
    public static function taxonomyGroups(): array
    {
        $tops = EaCategory::with(['children' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id')])
            ->whereNull('parent_id')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();

        $groups = [];
        foreach ($tops->filter(fn ($t) => $t->children->isNotEmpty()) as $t) {
            $groups[$t->id] = [$t->name, $t->children->pluck('name', 'id')->all()];
        }
        $other = $tops->filter(fn ($t) => $t->children->isEmpty())->pluck('name', 'id')->all();
        if ($other) {
            $groups['other'] = ['Other', $other];
        }

        return $groups;
    }

    public static function pairOptions(): array
    {
        return CurrencyPair::where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('symbol', 'id')->all();
    }

    private static function taxonomyTab(): Tabs\Tab
    {
        $sections = [];
        foreach (self::taxonomyGroups() as $key => [$label, $options]) {
            $sections[] = Section::make($label)->schema([
                CheckboxList::make("ea_cat_groups.$key")->hiddenLabel()->options($options)->columns(3),
            ]);
        }

        return Tabs\Tab::make('Categories and pairs')
            ->icon('heroicon-o-tag')
            ->schema([
                ...$sections,
                Section::make('Currency pairs')->schema([
                    CheckboxList::make('currency_pair_ids')->hiddenLabel()->options(self::pairOptions())->columns(4)
                        ->helperText('Changing categories or pairs locks them, so ea-hub will not overwrite them until you release them.'),
                ]),
            ]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Tabs::make('Content')->tabs([

                self::taxonomyTab(),

                Tabs\Tab::make('SEO')
                    ->icon('heroicon-o-magnifying-glass')
                    ->schema([
                        TextInput::make('slug')->label('Slug (URL)')->required()->maxLength(255)
                            ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')->unique(ignoreRecord: true)
                            ->validationMessages(['regex' => 'Use lowercase letters, numbers and single hyphens only.'])
                            ->live(debounce: 500)
                            ->afterStateUpdated(fn ($livewire, $component) => $livewire->validateOnly($component->getStatePath()))
                            ->prefix('/product/')
                            ->hint(fn (?Product $record, Get $get) => $record?->published_at !== null && $get('slug') !== $record->slug
                                ? 'Warning: this product is live. Changing the slug creates a 301 redirect from the old URL to the new one.'
                                : null)
                            ->hintColor('warning')
                            ->helperText(fn (Get $get) => 'Public URL: '.rtrim((string) config('services.frontend_url'), '/').'/product/'.$get('slug')
                                .'. Lowercase letters, numbers and hyphens. Editing locks it against ea-hub overwrites.'),
                        TextInput::make('sku')->label('EA ID (SKU)')->maxLength(32)
                            ->rule(fn (?Product $record) => Product::skuRule($record?->id))
                            ->disabled(fn (?Product $record) => (bool) $record?->skuLocked())
                            ->dehydrated(fn (?Product $record) => ! $record?->skuLocked())
                            ->hint(fn (?Product $record) => $record?->skuLocked() ? 'Locked: this EA has been published.' : null)
                            ->placeholder(Product::formatSku(1))
                            ->helperText('Public EA ID shown on the product page and in search data. Format '.Product::formatSku(1).'. Not the ea-hub link (external_id) and not the bestforextool checkout product/variation ID. Locked once the EA has been published.')
                            ->suffixAction(FormAction::make('suggestSku')->label('Suggest next ID')->icon('heroicon-o-sparkles')
                                ->visible(fn (?Product $record) => ! $record?->skuLocked())
                                ->action(function (Set $set) {
                                    try {
                                        $set('sku', Product::nextSku());
                                    } catch (\DomainException $e) {
                                        Notification::make()->danger()->title($e->getMessage())->send();
                                    }
                                })),
                        TextInput::make('meta_title')->label('SEO title')->maxLength(255)->live(debounce: 300)
                            ->hint(fn (?string $state) => mb_strlen((string) $state).' / 60')
                            ->hintColor(fn (?string $state) => mb_strlen((string) $state) > 60 ? 'warning' : 'gray')
                            ->helperText("Shown in Google. ' | Top10EA' is added automatically. 60 characters is the target (soft limit). Editing locks it against ea-hub overwrites."),
                        Textarea::make('meta_description')->label('Meta description')->rows(3)->live(debounce: 300)
                            ->hint(fn (?string $state) => mb_strlen((string) $state).' / 160')
                            ->hintColor(fn (?string $state) => mb_strlen((string) $state) > 160 ? 'warning' : 'gray')
                            ->helperText('160 characters is the target (soft limit). Editing locks it against ea-hub overwrites.'),
                        Select::make('robots')->options(['index' => 'Index', 'noindex' => 'Noindex'])->default('index')->required()->selectablePlaceholder(false)
                            ->helperText('Noindex removes this page from Google and the sitemap.'),
                        FileUpload::make('og_image')->label('Share image')->image()->disk('ea_images')
                            ->directory(fn ($record) => ($record?->slug ?? 'unknown').'/og')->visibility('public')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->helperText('1200x630 recommended. Empty = EA thumbnail.'),
                    ]),

                Tabs\Tab::make('Short Description')
                    ->icon('heroicon-o-bars-3-bottom-left')
                    ->schema([
                        Textarea::make('short_description')
                            ->label('Short Description')
                            ->helperText('Appears on the product page below the "View on vendor site" link. Keep it to 2–4 sentences.')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Description')
                    ->icon('heroicon-o-document-text')
                    ->schema([
                        MarkdownEditor::make('description_md')
                            ->label('Product Description (Markdown)')
                            ->helperText('Use the image button (📎) to upload images. They save to /images/eas/{slug}/content/ automatically.')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => $record?->slug.'/content')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Thumbnail')
                    ->icon('heroicon-o-photo')
                    ->schema([
                        FileUpload::make('thumbnail_file')
                            ->label('Product Thumbnail')
                            ->helperText('Shown on the product card and hero area. Recommended size: 800×600px.')
                            ->image()
                            ->imagePreviewHeight('200')
                            ->disk('ea_images')
                            ->directory(fn ($record) => $record?->slug)
                            ->visibility('public')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Gallery')
                    ->icon('heroicon-o-photo')
                    ->schema([
                        Repeater::make('gallery_images')
                            ->label('Gallery Images')
                            ->helperText('These appear as a scrollable gallery on the product page.')
                            ->schema([
                                FileUpload::make('file')
                                    ->label('Image')
                                    ->image()
                                    ->imagePreviewHeight('120')
                                    ->disk('ea_images')
                                    ->directory(fn ($record) => ($record?->slug ?? 'unknown').'/gallery')
                                    ->visibility('public')
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->columnSpan(1),
                                TextInput::make('alt_text')
                                    ->label('Alt text / Caption')
                                    ->placeholder('e.g. Backtest results 2024')
                                    ->columnSpan(1),
                                Select::make('section')
                                    ->label('Section')
                                    ->options(['overview' => 'Overview', 'set_file' => 'Set Review'])
                                    ->default('overview')
                                    ->columnSpan(1),
                            ])
                            ->columns(3)
                            ->addActionLabel('Add image')
                            ->reorderable()
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Set Review')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->schema([
                        MarkdownEditor::make('sr_seo_introduction')
                            ->label('Introduction')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => $record?->slug.'/set-review')
                            ->columnSpanFull(),
                        MarkdownEditor::make('sr_customization_guidance')
                            ->label('Customization Guidance')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => $record?->slug.'/set-review')
                            ->columnSpanFull(),
                        MarkdownEditor::make('sr_final_verdict')
                            ->label('Final Verdict')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => $record?->slug.'/set-review')
                            ->columnSpanFull(),
                    ]),

            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('thumbnail_url')
                    ->label('Thumb')
                    ->width(60)->height(45)
                    ->defaultImageUrl('/images/placeholder.png'),
                TextColumn::make('name')->searchable()->sortable()->weight('bold'),
                TextColumn::make('sku')->label('EA ID')->searchable()->sortable()->placeholder('—'),
                TextColumn::make('slug')->searchable()->color('gray')->size('sm'),
                TextColumn::make('platform')->badge(),
                TextColumn::make('version')->color('gray')->size('sm'),
                TextColumn::make('status')->badge()->sortable()
                    ->color(fn (string $state) => match ($state) {
                        Product::IN_REVIEW => 'warning',
                        Product::PUBLISHED => 'success',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state) => str($state)->replace('_', ' ')->headline()->toString()),
            ])
            ->defaultSort('name')
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    Product::DRAFT => 'Draft', Product::IN_REVIEW => 'In review', Product::PUBLISHED => 'Published',
                ]),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Edit content'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
