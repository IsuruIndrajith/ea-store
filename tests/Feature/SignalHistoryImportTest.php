<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\SignalsRelationManager;
use App\Models\Product;
use App\Models\ProductSignal;
use App\Models\User;
use App\Services\PositionsCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SignalHistoryImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Time;Type;Volume;Symbol;Price;Volume;Time;Price;Commission;Swap;Profit';

    private const FIELDS = ['growth_history', 'profit', 'balance', 'initial_deposit', 'deposits', 'withdrawals', 'algo_trading_pct', 'max_deposit_load_pct', 'trading_activity_pct'];

    private static function fixture(): string
    {
        return file_get_contents(base_path('tests/fixtures/mt5_positions.csv'));
    }

    private function signal(array $a = []): ProductSignal
    {
        $p = Product::create(['slug' => 'ea', 'name' => 'ea', 'version' => 'v1', 'platform' => 'MT5', 'market' => 'X', 'price_cents' => 100, 'sale_price_cents' => 100, 'is_active' => true]);

        return $p->signals()->create($a + ['mql5_signal_id' => 1, 'is_primary' => true]);
    }

    private function manager(ProductSignal $s)
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();
        $this->actingAs($u);

        return Livewire::test(SignalsRelationManager::class, ['ownerRecord' => $s->product, 'pageClass' => EditProduct::class]);
    }

    private function import(ProductSignal $s, string $csv, string $name = 'h.csv')
    {
        return $this->manager($s)->callTableAction('import_history', $s, ['csv' => UploadedFile::fake()->createWithContent($name, $csv)]);
    }

    private function assertNoTempUploads(): void
    {
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::path()));
    }

    public function test_maths_with_deposit_withdrawal_and_equal_timestamps(): void
    {
        $d = PositionsCsv::parse(self::fixture());
        $this->assertSame([[0, '2026-01-05', 0], [1, '2026-01-10', 10.0], [2, '2026-01-20', -1.0], [3, '2026-02-03', 48.5], [4, '2026-02-03', 33.65]], $d['growth_history']);
        $this->assertSame([2026 => [1 => -1.0, 2 => 35.0]], $d['monthly_returns']);
        $this->assertSame(
            ['profit' => 25.0, 'balance' => 135.0, 'initial_deposit' => 100.0, 'deposits' => 90.0, 'withdrawals' => 80.0, 'trade_count' => 4],
            array_diff_key($d, array_flip(['growth_history', 'monthly_returns'])),
        );
    }

    public function test_thousands_separators(): void
    {
        $d = PositionsCsv::parse(self::HEADER."\n2026.01.02 00:00:00;Buy;1;X;1;1;2026.01.02 00:00:00;1;;;1\u{00A0}000\n2026.01.01 00:00:00;Balance;;;;;;;;;10 000");
        $this->assertSame(11000.0, $d['balance']);
    }

    public function test_long_history_is_thinned_keeping_first_and_last(): void
    {
        $rows = [];
        for ($i = 600; $i >= 1; $i--) {
            $t = sprintf('2026.01.02 %02d:%02d:00', intdiv($i, 60), $i % 60);
            $rows[] = "$t;Buy;1;X;1;1;$t;1;;;1";
        }
        $d = PositionsCsv::parse(self::HEADER."\n".implode("\n", $rows)."\n2026.01.01 00:00:00;Balance;;;;;;;;;100");
        $this->assertSame(600, $d['trade_count']);
        $this->assertCount(500, $d['growth_history']);
        $this->assertSame([0, '2026-01-01', 0], $d['growth_history'][0]);
        $this->assertSame([600, '2026-01-02', 600.0], $d['growth_history'][499]);
    }

    public static function badFiles(): array
    {
        $h = self::HEADER."\n";
        $dep = '2026.01.01 00:00:00;Balance;;;;;;;;;100';
        $trade = fn (string $profit = '1', string $close = '2026.01.02 00:00:00', string $type = 'Buy') => "2026.01.02 00:00:00;$type;1;X;1;1;$close;1;;;$profit\n";

        return [
            'wrong header' => ["Ticket,Open Time,Type\n1,2,3", 'MT4 files are not supported yet'],
            'column count' => [$h.'a;b;c', 'Line 2 does not have 11 columns'],
            'row type' => [$h.$trade(type: 'Credit').$dep, 'Unknown row type "Credit" on line 2'],
            'bad number' => [$h.$trade('abc').$dep, 'Bad number on line 2'],
            'bad date' => [$h.$trade(close: '2026.02.30 00:00:00').$dep, 'Bad date on line 2'],
            'no deposit first' => [$h.$trade(), 'must start with a deposit'],
            'empty balance' => [$h.$trade()."2026.01.01 12:00:00;Balance;;;;;;;;;-100\n".$dep, 'zero or negative'],
            'no trades' => [$h.$dep, 'no trades'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_rejected_file_leaves_record_unchanged(string $csv, string $message): void
    {
        $s = $this->signal(['profit' => 7, 'monthly_returns' => ['2025' => ['1' => 1]]]);
        $before = $s->fresh()->getAttributes();

        $this->import($s, $csv)->assertHasNoTableActionErrors()->assertNotified('Import failed, nothing was changed');
        $this->assertSame($before, $s->fresh()->getAttributes());
        $this->assertNoTempUploads();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        PositionsCsv::parse($csv);
    }

    public function test_import_action_saves_history_and_keeps_widget_and_risk_values(): void
    {
        $s = $this->signal(['growth_pct' => 34, 'trades' => 9, 'equity' => 50, 'max_drawdown_pct' => 5]);

        $this->import($s, self::fixture())->assertHasNoTableActionErrors()->assertNotified('History imported');
        $s->refresh();
        $this->assertCount(5, $s->growth_history);
        $this->assertSame([2026 => [1 => -1, 2 => 35]], $s->monthly_returns);
        $this->assertSame([25.0, 135.0, 100.0, 90.0, 80.0], [$s->profit, $s->balance, $s->initial_deposit, $s->deposits, $s->withdrawals]);
        $this->assertSame([34.0, 9, 50.0, 5.0], [$s->growth_pct, $s->trades, $s->equity, $s->max_drawdown_pct]);
        $this->assertNotNull($s->stats_updated_at);
        $this->assertNoTempUploads();
    }

    public function test_retry_after_rejected_file_works(): void
    {
        $s = $this->signal();

        $this->import($s, 'nope')->assertNotified('Import failed, nothing was changed')
            ->callTableAction('import_history', $s, ['csv' => UploadedFile::fake()->createWithContent('h.csv', self::fixture())])
            ->assertHasNoTableActionErrors()->assertNotified('History imported');
        $this->assertCount(5, $s->fresh()->growth_history);
        $this->assertNoTempUploads();
    }

    public function test_reimport_of_same_file_restamps_stats_updated_at(): void
    {
        $s = $this->signal();
        $this->import($s, self::fixture());
        $this->travel(1)->days();
        $this->import($s->fresh(), self::fixture());
        $this->assertTrue($s->fresh()->stats_updated_at->isSameDay(now()));
    }

    public function test_non_csv_extension_is_refused(): void
    {
        $s = $this->signal();
        $this->import($s, self::fixture(), 'h.txt')->assertHasTableActionErrors(['csv']);
        $this->assertNull($s->fresh()->growth_history);
    }

    public function test_edit_form_saves_new_fields_and_limits_percentages(): void
    {
        $s = $this->signal(['growth_pct' => 34, 'monthly_returns' => ['2026' => ['1' => 10, '2' => 10]]]);
        $this->manager($s)->mountTableAction('edit', $s)->assertSee('Monthly returns compounded: 21%')
            ->setTableActionData(['algo_trading_pct' => 101])->callMountedTableAction()->assertHasTableActionErrors(['algo_trading_pct'])
            ->setTableActionData(['algo_trading_pct' => 99, 'profit' => 12.5])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame([99.0, 12.5], [$s->fresh()->algo_trading_pct, $s->fresh()->profit]);
    }

    public function test_new_fields_are_in_detail_only(): void
    {
        $this->signal(['profit' => 25, 'algo_trading_pct' => 99, 'growth_history' => [[0, '2026-01-05', 0], [1, '2026-01-10', 10.5]]]);

        $r = $this->getJson('/api/signal-rankings/ea')->assertOk();
        $this->assertSame([], array_diff(self::FIELDS, array_keys($r->json('data'))));
        $this->assertSame([[0, '2026-01-05', 0], [1, '2026-01-10', 10.5]], $r->json('data.growth_history'));
        $this->assertNull($r->json('data.balance'));
        $this->assertSame(1, substr_count(strtolower($r->getContent()), 'mql5')); // signal_url only

        $this->assertSame([], array_intersect(self::FIELDS, array_keys($this->getJson('/api/signal-rankings')->json('data.0'))));
    }
}
