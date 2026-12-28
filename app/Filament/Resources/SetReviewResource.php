<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SetReviewResource\Pages;
use App\Models\ContentDraft;
use App\Models\SetReview;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SetReviewResource extends Resource
{
    protected static ?string $model = SetReview::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Setting Reviews';

    protected static ?string $modelLabel = 'Setting Review';

    protected static ?string $pluralModelLabel = 'Setting Reviews';

    /** Only admins use this backend: every edit and status change requires the admin role. */
    public static function canEdit($record): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Tabs::make('Set Review')->tabs([

                Tabs\Tab::make('SEO & Meta')
                    ->icon('heroicon-o-magnifying-glass')
                    ->schema([
                        TextInput::make('h1')
                            ->label('Page Heading (H1)')
                            ->helperText('The main title shown at the top of the page.')
                            ->columnSpanFull(),
                        TextInput::make('slug')
                            ->label('URL Slug')
                            ->helperText(fn (?SetReview $record) => $record?->published_at !== null
                                ? 'Locked: this page has been live, so its URL cannot change.'
                                : 'e.g. hedgehog-mt5-settings-guide → /setting-reviews/hedgehog-mt5-settings-guide')
                            ->disabled(fn (?SetReview $record) => $record?->published_at !== null)
                            ->prefix('/setting-reviews/')
                            ->columnSpanFull(),
                        TextInput::make('meta_title')
                            ->label('SEO title')
                            ->helperText('Browser tab & Google title. Aim for 50–60 characters. Required to publish.')
                            ->live(debounce: 300)
                            ->hint(fn (?string $state) => mb_strlen((string) $state).' / 60')
                            ->hintColor(fn (?string $state) => mb_strlen((string) $state) > 60 ? 'warning' : 'gray')
                            ->columnSpanFull(),
                        Textarea::make('meta_description')
                            ->label('Meta description')
                            ->helperText('Google snippet. Aim for 150–160 characters. Required to publish.')
                            ->live(debounce: 300)
                            ->hint(fn (?string $state) => mb_strlen((string) $state).' / 160')
                            ->hintColor(fn (?string $state) => mb_strlen((string) $state) > 160 ? 'warning' : 'gray')
                            ->rows(3)
                            ->columnSpanFull(),
                        Select::make('robots')->options(['index' => 'Index', 'noindex' => 'Noindex'])->default('index')->required()->selectablePlaceholder(false)
                            ->helperText('Noindex removes this page from Google and the sitemap.')
                            ->columnSpanFull(),
                        FileUpload::make('og_image')->label('Share image')->image()->imageEditor()->imageEditorAspectRatios([null, '16:9', '4:3', '1:1'])->disk('ea_images')->directory('set-reviews/og')->visibility('public')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->helperText('1200x630 recommended. Empty = thumbnail.')
                            ->columnSpanFull(),
                        TextInput::make('focus_keyword')
                            ->label('Focus Keyword')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Thumbnail')
                    ->icon('heroicon-o-photo')
                    ->schema([
                        FileUpload::make('thumbnail_file')
                            ->label('Set Review Thumbnail')
                            ->helperText('Shown as the cover image.')
                            ->image()
                            ->imageEditor()->imageEditorAspectRatios([null, '16:9', '4:3', '1:1'])
                            ->imagePreviewHeight('200')
                            ->disk('ea_images')
                            ->directory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->visibility('public')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Set-file screenshots')
                    ->icon('heroicon-o-camera')
                    ->schema([
                        Repeater::make('editor_images')
                            ->label('Set-file screenshots')
                            ->helperText('Every picture under "Set File Screenshots" on the page, the ones from ea-hub included. Once saved here, this list is yours: resending from ea-hub does not change it, so add new screenshots here.')
                            ->schema([
                                FileUpload::make('file')
                                    ->label('Image')
                                    ->image()
                                    ->imageEditor()->imageEditorAspectRatios([null, '16:9', '4:3', '1:1'])
                                    ->imageResizeTargetWidth('1600')->imageResizeMode('contain')->imageResizeUpscale(false)
                                    ->imagePreviewHeight('120')
                                    ->disk('ea_images')
                                    ->directory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                                    ->visibility('public')
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->columnSpan(1),
                                TextInput::make('alt_text')
                                    ->label('Alt text')
                                    ->placeholder('e.g. Set file inputs, XAUUSD M15')
                                    ->columnSpan(1),
                            ])
                            ->columns(2)
                            ->addActionLabel('Add screenshot')
                            ->reorderable()
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Introduction')
                    ->icon('heroicon-o-document-text')
                    ->schema([
                        MarkdownEditor::make('seo_introduction')
                            ->label('Introduction')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Set Files')
                    ->icon('heroicon-o-document-duplicate')
                    ->schema([
                        Repeater::make('set_files')
                            ->label('Set Files')
                            ->helperText('Each set file with its full configuration guide.')
                            ->schema([
                                TextInput::make('name')
                                    ->label('Set File Name')
                                    ->required()
                                    ->columnSpanFull(),
                                MarkdownEditor::make('body_md')
                                    ->label('Configuration Guide')
                                    ->fileAttachmentsDisk('ea_images')
                                    ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                                    ->columnSpanFull(),
                            ])
                            ->addActionLabel('Add set file')
                            ->collapsible()
                            ->itemLabel(fn (array $state) => $state['name'] ?? 'Set File')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Load Steps')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->schema([
                        Repeater::make('load_set_steps')
                            ->label('How to Load the Set File')
                            ->helperText('Step-by-step loading instructions per platform (e.g. MT4, MT5).')
                            ->schema([
                                TextInput::make('platform')
                                    ->label('Platform')
                                    ->placeholder('e.g. MetaTrader 4, MetaTrader 5')
                                    ->required()
                                    ->columnSpanFull(),
                                MarkdownEditor::make('steps')
                                    ->label('Steps')
                                    ->fileAttachmentsDisk('ea_images')
                                    ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                                    ->columnSpanFull(),
                            ])
                            ->addActionLabel('Add platform')
                            ->collapsible()
                            ->itemLabel(fn (array $state) => $state['platform'] ?? 'Platform')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Configuration')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->schema([
                        MarkdownEditor::make('customization_guidance')
                            ->label('Customization Guidance')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->columnSpanFull(),
                        MarkdownEditor::make('customization_cautions')
                            ->label('Cautions')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->columnSpanFull(),
                        MarkdownEditor::make('config_strengths_limitations')
                            ->label('Strengths & Limitations')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->columnSpanFull(),
                        Textarea::make('who_should_use')
                            ->label('Who Should Use This')
                            ->helperText('Write as markdown, or put each bullet point on its own line.')
                            ->rows(5)
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Extra sections')
                    ->icon('heroicon-o-table-cells')
                    ->schema([
                        Textarea::make('specs_table')->label('Specs table')->rows(8)->helperText('JSON list of rows, e.g. [{"parameter":"Platform","value":"MT5"}].')->columnSpanFull(),
                        Textarea::make('requirements_table')->label('Requirements table')->rows(8)->helperText('JSON list of rows.')->columnSpanFull(),
                        Textarea::make('set_comparison_table')->label('Set comparison table')->rows(8)->helperText('JSON list of rows.')->columnSpanFull(),
                        Textarea::make('detailed_parameter_analysis')->label('Detailed parameter analysis')->rows(8)->helperText('Text or JSON, kept as sent by ea-hub.')->columnSpanFull(),
                        Textarea::make('product_page_cta')->label('Product page call to action')->rows(3)->columnSpanFull(),
                        Textarea::make('review_methodology')->label('Review methodology')->rows(4)->columnSpanFull(),
                    ]),

                Tabs\Tab::make('FAQs')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->schema([
                        Repeater::make('faqs')
                            ->label('Frequently Asked Questions')
                            ->schema([
                                TextInput::make('question')
                                    ->label('Question')
                                    ->required()
                                    ->columnSpanFull(),
                                Textarea::make('answer')
                                    ->label('Answer')
                                    ->rows(4)
                                    ->columnSpanFull(),
                            ])
                            ->addActionLabel('Add FAQ')
                            ->collapsible()
                            ->itemLabel(fn (array $state) => $state['question'] ?? 'FAQ')
                            ->columnSpanFull(),
                    ]),

                Tabs\Tab::make('Verdict')
                    ->icon('heroicon-o-star')
                    ->schema([
                        MarkdownEditor::make('final_verdict')
                            ->label('Final Verdict')
                            ->fileAttachmentsDisk('ea_images')
                            ->fileAttachmentsDirectory(fn ($record) => ($record?->product_slug ?? 'unknown').'/set-review')
                            ->columnSpanFull(),
                        Textarea::make('risk_disclaimer')
                            ->label('Risk Disclaimer')
                            ->helperText('Required to publish.')
                            ->rows(4)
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
                    ->width(60)->height(45),
                TextColumn::make('h1')->label('Title')->searchable()->limit(50)->weight('bold'),
                TextColumn::make('product_slug')->label('EA')->searchable()->color('gray')->size('sm'),
                TextColumn::make('slug')->label('URL slug')->color('primary')->size('sm')
                    ->formatStateUsing(fn ($state) => '/setting-reviews/'.$state),
                TextColumn::make('status')->badge()->sortable()
                    ->color(fn (string $state) => $state === SetReview::PUBLISHED ? 'success' : 'gray')
                    // in_review is legacy: shown and treated as Draft
                    ->formatStateUsing(fn (string $state) => $state === SetReview::PUBLISHED ? 'Published' : 'Draft'),
                TextColumn::make('pending_draft')->label('Regenerated')->badge()->color('warning')
                    ->state(fn ($record) => ContentDraft::pendingFor($record) ? 'New draft pending' : null),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([SetReview::DRAFT => 'Draft', SetReview::PUBLISHED => 'Published'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        SetReview::DRAFT => $query->whereIn('status', [SetReview::DRAFT, SetReview::IN_REVIEW]),
                        SetReview::PUBLISHED => $query->where('status', SetReview::PUBLISHED),
                        default => $query,
                    }),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Edit'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSetReviews::route('/'),
            'edit' => Pages\EditSetReview::route('/{record}/edit'),
            'draft' => Pages\EditSetReviewDraft::route('/{record}/draft'),
        ];
    }
}
