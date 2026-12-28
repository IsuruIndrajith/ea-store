<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Growth and money figures from an MT5 "positions" history export (`;` separated, newest first).
 * Growth compounds per closed trade, so deposits and withdrawals never count as growth.
 */
class PositionsCsv
{
    private const HEADER = ['Time', 'Type', 'Volume', 'Symbol', 'Price', 'Volume', 'Time', 'Price', 'Commission', 'Swap', 'Profit'];

    private const MAX_POINTS = 500;

    private const WRONG_FILE = 'This is not an MT5 positions export. Export the positions history from MT5 as CSV. MT4 files are not supported yet.';

    /**
     * @return array<string, mixed> product_signals columns, plus 'trade_count'
     *
     * @throws InvalidArgumentException with a message safe to show to the editor
     */
    public static function parse(string $contents): array
    {
        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException(self::WRONG_FILE);
        }
        $lines = preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $contents));
        if (str_getcsv(array_shift($lines), ';', '"', '') !== self::HEADER) {
            throw new InvalidArgumentException(self::WRONG_FILE);
        }

        $events = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $n = $i + 2;
            $c = str_getcsv($line, ';', '"', '');
            if (count($c) !== count(self::HEADER)) {
                throw new InvalidArgumentException("Line $n does not have 11 columns. ".self::WRONG_FILE);
            }
            if ($c[1] === 'Balance') {
                $events[] = ['time' => self::date($c[0], $n), 'trade' => false, 'amount' => self::number($c[10], $n)];
            } elseif ($c[1] === 'Buy' || $c[1] === 'Sell') {
                $net = 0.0;
                foreach ([8, 9, 10] as $k) {
                    $net += trim($c[$k]) === '' ? 0.0 : self::number($c[$k], $n);
                }
                $events[] = ['time' => self::date($c[6], $n), 'trade' => true, 'amount' => $net];
            } else {
                throw new InvalidArgumentException("Unknown row type \"{$c[1]}\" on line $n.");
            }
        }

        // The file is newest first; usort is stable, so equal times keep the reversed file order.
        $events = array_reverse($events);
        usort($events, fn ($a, $b) => $a['time'] <=> $b['time']);

        if (! $events || $events[0]['trade'] || $events[0]['amount'] <= 0) {
            throw new InvalidArgumentException('The history must start with a deposit (a positive Balance row). Export the full history.');
        }

        $initial = $events[0]['amount'];
        $balance = $growth = $deposits = $withdrawals = $profit = 0.0;
        $months = [];
        $history = [[0, $events[0]['time']->format('Y-m-d'), 0]];
        foreach ($events as $i => ['time' => $time, 'trade' => $trade, 'amount' => $amount]) {
            if (! $trade) {
                $balance += $amount;
                if ($i > 0) {
                    $amount > 0 ? $deposits += $amount : $withdrawals -= $amount;
                }

                continue;
            }
            if (round($balance, 2) <= 0) {
                throw new InvalidArgumentException('The balance is zero or negative before the trade closed on '.$time->format('Y.m.d H:i:s').'. Export the full history.');
            }
            $factor = ($balance + $amount) / $balance;
            $growth = (1 + $growth) * $factor - 1;
            [$y, $m] = [(int) $time->format('Y'), (int) $time->format('n')];
            $months[$y][$m] = ($months[$y][$m] ?? 1.0) * $factor;
            $balance += $amount;
            $profit += $amount;
            $history[] = [count($history), $time->format('Y-m-d'), round($growth * 100, 2)];
        }

        $trades = count($history) - 1;
        if ($trades === 0) {
            throw new InvalidArgumentException('The file has no trades.');
        }

        // shortcut: at most 500 chart points, raise MAX_POINTS if the chart needs more detail.
        if ($trades > self::MAX_POINTS) {
            $step = $trades / (self::MAX_POINTS - 1);
            $history = array_map(fn ($i) => $history[(int) round($i * $step)], range(0, self::MAX_POINTS - 1));
        }

        return [
            'growth_history' => $history,
            'monthly_returns' => array_map(fn ($y) => array_map(fn ($f) => round(($f - 1) * 100, 2), $y), $months),
            'profit' => round($profit, 2),
            'balance' => round($balance, 2),
            'initial_deposit' => round($initial, 2),
            'deposits' => round($deposits, 2),
            'withdrawals' => round($withdrawals, 2),
            'trade_count' => $trades,
        ];
    }

    private static function number(string $v, int $line): float
    {
        $c = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $v);
        // The upper bound keeps values inside the decimal(14,2) columns.
        if (! is_numeric($c) || abs((float) $c) >= 1e11) {
            throw new InvalidArgumentException("Bad number on line $line.");
        }

        return (float) $c;
    }

    private static function date(string $v, int $line): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y.m.d H:i:s', $v, new DateTimeZone('UTC'));
        if (! $d || $d->format('Y.m.d H:i:s') !== $v) {
            throw new InvalidArgumentException("Bad date on line $line.");
        }

        return $d;
    }
}
