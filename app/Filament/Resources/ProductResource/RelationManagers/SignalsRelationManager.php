<?php

namespace App\Filament\Resources\ProductResource\RelationManagers;

use App\Models\ProductSignal;
use App\Services\Mql5Widget;
use App\Services\PositionsCsv;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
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
        $money = fn (string $f, string $label) => $num($f, $label)->minValue(-999999999999.99)->maxValue(999999999999.99);
        $pct = fn (string $f, string $label) => $num($f, $label)->minValue(0)->maxValue(100);

        return $form->schema([
            TextInput::make('mql5_signal_id')->label('Signal ID')->disabled()->dehydrated(false),
            Toggle::make('is_primary')->label('Primary signal')->helperText('The signal shown in the public rankings. Only one per EA; turning this on turns the others off.'),
            Placeholder::make('growth_check')->label('Growth check (read only)')
                ->content(function (?ProductSignal $record) {
                    $months = collect($record?->monthly_returns ?? [])->flatMap(fn ($m) => array_values((array) $m))->filter(fn ($v) => is_numeric($v));
                    $total = $months->isEmpty() ? '-' : round(($months->reduce(fn ($g, $v) => $g * (1 + $v / 100), 1) - 1) * 100, 2).'%';

                    return 'Growth % (auto): '.($record?->growth_pct === null ? '-' : $record->growth_pct.'%').'. Monthly returns compounded: '.$total
                        .'. Shown on the site: monthly gain '.(($gain = $record?->monthlyGain()) === null ? 'n/a' : $gain.'%').', '.($record?->daysInHistory() ?? 'n/a').' days in history.';
                }),
            $num('monthly_gain_pct', 'Monthly gain %', 'Average month since the start. Only used while growth or weeks are missing, otherwise the store works it out. "Monthly growth" on MQL5 is only the last month.'),
            $num('max_drawdown_pct', 'Max drawdown %', 'Score needs this or the profit factor.'),
            $num('profit_factor', 'Profit factor'),
            $num('recovery_factor', 'Recovery factor'),
            $num('win_rate_pct', 'Win rate %'),
            $num('sharpe', 'Sharpe ratio'),
            $num('weeks', 'Weeks of track record', 'Shown as days in history. Update it each time you edit these figures.')->integer()->minValue(0)->maxValue(100000),
            $num('trades_per_week', 'Trades per week'),
            $num('avg_holding_hours', 'Average holding time (hours)'),
            $num('long_pct', 'Long trades %'),
            $money('profit', 'Profit'),
            $money('balance', 'Balance'),
            $money('initial_deposit', 'Initial deposit'),
            $money('deposits', 'Deposits (after the initial one)'),
            $money('withdrawals', 'Withdrawals'),
            $pct('algo_trading_pct', 'Algo trading %'),
            $pct('max_deposit_load_pct', 'Max deposit load %'),
            $pct('trading_activity_pct', 'Trading activity %'),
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
            ->actions([Tables\Actions\EditAction::make(), $this->refreshAction(false), $this->importAction()]);
    }

    private function importAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('import_history')->label('Import history CSV')->icon('heroicon-o-arrow-up-tray')
            ->form([
                FileUpload::make('csv')->label('MT5 positions CSV')->required()->storeFiles(false)->maxSize(5120)
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                    ->rules(['extensions:csv'])
                    ->helperText('Replaces the growth chart, monthly returns, profit, balance, initial deposit, deposits and withdrawals. The file is not kept.'),
            ])
            ->action(function (ProductSignal $record, array $data) {
                try {
                    $stats = PositionsCsv::parse($data['csv']->get());
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('Import failed, nothing was changed')->body(e($e->getMessage()))->danger()->persistent()->send();

                    return;
                } finally {
                    $data['csv']->delete(); // the history is private: do not leave it in livewire-tmp
                }
                $trades = $stats['trade_count'];
                unset($stats['trade_count']);
                $record->forceFill($stats + ['stats_updated_at' => now()])->save();

                $history = $stats['growth_history'];
                $growth = end($history)[2];
                $auto = $record->growth_pct;
                // "Clearly different": more than 5 points and more than 10% of the MQL5 figure.
                $differs = $auto !== null && abs($growth - $auto) > max(5, abs($auto) * 0.1);
                Notification::make()->title('History imported')
                    ->body("Calculated growth {$growth}% from $trades trades. MQL5 growth: ".($auto === null ? 'not fetched yet' : "{$auto}%").($differs ? '. These differ a lot: check that this file belongs to this signal.' : '.'))
                    ->{$differs ? 'warning' : 'success'}()->persistent()->send();
            });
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
