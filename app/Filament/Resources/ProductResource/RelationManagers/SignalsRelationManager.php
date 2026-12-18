<?php

namespace App\Filament\Resources\ProductResource\RelationManagers;

use App\Models\ProductSignal;
use App\Services\Mql5Widget;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class SignalsRelationManager extends RelationManager
{
    protected static string $relationship = 'signals';

    protected static ?string $title = 'Live signals';

    public function form(Form $form): Form
    {
        $num = fn (string $f, string $label, string $help = '') => TextInput::make($f)->label($label)->numeric()->minValue(-99999999.99)->maxValue(99999999.99)->nullable()->helperText($help ?: null);

        return $form->schema([
            TextInput::make('mql5_signal_id')->label('Signal ID')->disabled()->dehydrated(false),
            Toggle::make('is_primary')->label('Primary signal')->helperText('The signal shown in the public rankings. Only one per EA; turning this on turns the others off.'),
            $num('monthly_gain_pct', 'Monthly gain %'),
            $num('max_drawdown_pct', 'Max drawdown %', 'Score needs this or the profit factor.'),
            $num('profit_factor', 'Profit factor'),
            $num('recovery_factor', 'Recovery factor'),
            $num('win_rate_pct', 'Win rate %'),
            $num('sharpe', 'Sharpe ratio'),
            $num('weeks', 'Weeks of track record')->integer()->minValue(0)->maxValue(100000),
            $num('trades_per_week', 'Trades per week'),
            $num('avg_holding_hours', 'Average holding time (hours)'),
            $num('long_pct', 'Long trades %'),
            TagsInput::make('symbols')->label('Symbols')->helperText('Press Enter after each symbol.'),
            Textarea::make('monthly_returns')->label('Monthly returns (JSON)')->rows(4)
                ->helperText('Example: {"2026":{"1":5.2,"2":-1.1}}')
                ->formatStateUsing(fn ($state) => is_array($state) ? json_encode($state) : $state)
                ->dehydrateStateUsing(fn ($state) => is_string($state) && $state !== '' ? json_decode($state, true) : null)
                ->rule(fn () => function (string $a, $v, \Closure $fail) {
                    if ($v !== null && $v !== '' && ! is_array(json_decode((string) $v, true))) {
                        $fail('Enter valid JSON like {"2026":{"1":5.2}}.');
                    }
                }),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('mql5_signal_id')->label('Signal ID'),
                Tables\Columns\IconColumn::make('is_primary')->label('Primary')->boolean(),
                Tables\Columns\TextColumn::make('growth_pct')->label('Growth % (auto)'),
                Tables\Columns\TextColumn::make('trades')->label('Trades (auto)'),
                Tables\Columns\TextColumn::make('widget_fetched_at')->label('Last refreshed')->since()->placeholder('Never'),
                Tables\Columns\TextColumn::make('max_drawdown_pct')->label('Max DD %'),
                Tables\Columns\TextColumn::make('score')->label('Score')->state(fn (ProductSignal $r) => $r->score() ?? '-'),
                Tables\Columns\TextColumn::make('stats_updated_at')->label('Stats edited')->since()->placeholder('Never'),
            ])
            ->headerActions([$this->refreshAction(true)])
            ->actions([Tables\Actions\EditAction::make(), $this->refreshAction(false)]);
    }

    private function refreshAction(bool $all): Tables\Actions\Action
    {
        return Tables\Actions\Action::make($all ? 'refresh_all' : 'refresh')->label('Refresh from MQL5')->icon('heroicon-o-arrow-path')
            ->action(function (?ProductSignal $record = null) use ($all) {
                $rows = $all ? $this->getOwnerRecord()->signals : collect([$record]);
                $ok = $rows->values()->filter(function ($s, $i) {
                    $i > 0 && sleep(2); // same pause as signals:refresh

                    return app(Mql5Widget::class)->refresh($s);
                })->count();
                Notification::make()->title("Refreshed $ok of {$rows->count()}")->{$ok === $rows->count() ? 'success' : 'warning'}()->send();
            });
    }
}
