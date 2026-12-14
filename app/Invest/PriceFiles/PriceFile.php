<?php

namespace App\Invest\PriceFiles;

use App\Imports\Csv\CsvFile;
use App\Invest\DisplayOrder;
use App\Invest\Prices;
use App\Invest\SymbolsOnDays;
use App\Money\AmountException;
use App\Money\Price;
use App\Support\DateOnly;
use App\Support\Show;
use Illuminate\Support\Facades\DB;

/**
 * A price file read with its columns (Keep 0.5, plan section F): date, symbol
 * and price on each row, matched to a security by the symbol it had on the
 * row's day, and set against the prices Keep already has. Nothing is written
 * here; App\Invest\Prices::apply() writes what the preview shows.
 *
 * Each row ends in one state:
 * - add: a price for a day that has none;
 * - replace: a different price for a day that has one (the old one shown);
 * - same: the price Keep already has for that day (nothing changes);
 * - unknown: no security has that symbol on that day: listed and skipped
 *   ("Symbols are yours": Keep doesn't add a security from a price file);
 * - unreadable: no date, a date that isn't one, no symbol, no price, or a
 *   price that isn't one (below zero, more than 12 decimal places): listed
 *   with the reason;
 * - repeat: the same security, day and price as an earlier row: skipped;
 * - conflict: two rows give one security different prices for one day: none
 *   of them is used, and each says which lines disagree.
 */
final class PriceFile
{
    public const ADD = 'add';

    public const REPLACE = 'replace';

    public const SAME = 'same';

    public const UNKNOWN = 'unknown';

    public const UNREADABLE = 'unreadable';

    public const REPEAT = 'repeat';

    public const CONFLICT = 'conflict';

    /**
     * @param  list<array{line: int, date: string|null, date_text: string, symbol: string, security_id: int|null, price: Price|null, price_text: string, state: string, reason: string|null, old: Price|null, old_source: string|null}>  $rows
     */
    private function __construct(public readonly array $rows) {}

    public static function read(CsvFile $file, PriceFileColumns $columns): self
    {
        $names = $file->columnNames();
        $index = array_flip($names);
        $symbols = new SymbolsOnDays;
        $existing = app(Prices::class)->existing();
        $rows = [];

        foreach ($file->dataRows() as $line => $cells) {
            $cell = static fn (?string $column): string => $column === null ? '' : trim((string) ($cells[$index[$column]] ?? ''));
            $row = [
                'line' => (int) $line, 'date' => null, 'date_text' => $cell($columns->date), 'symbol' => mb_strtoupper($cell($columns->symbol)),
                'security_id' => null, 'price' => null, 'price_text' => $cell($columns->price), 'state' => '', 'reason' => null, 'old' => null, 'old_source' => null,
            ];

            [$row['date'], $problem] = self::date($row['date_text'], $columns);
            $problem ??= $row['symbol'] === '' ? 'There is no symbol.' : null;

            if ($problem === null) {
                [$row['price'], $problem] = self::price($row['price_text'], $columns->decimalMark);
            }

            if ($problem !== null) {
                $rows[] = ['state' => self::UNREADABLE, 'reason' => $problem] + $row;

                continue;
            }

            $row['security_id'] = $symbols->find($row['symbol'], $row['date']);

            if ($row['security_id'] === null) {
                $otherDays = $symbols->isEverUsed($row['symbol']);
                $rows[] = ['state' => self::UNKNOWN, 'other_days' => $otherDays, 'reason' => $otherDays
                    ? sprintf('%s isn\'t a security\'s symbol in Keep on %s, only on other days: skipped.', $row['symbol'], Show::shortDay($row['date']))
                    : sprintf('%s isn\'t a security in Keep: skipped.', $row['symbol'])] + $row;

                continue;
            }

            $rows[] = $row;
        }

        // One price per security per day: a repeat is skipped, a disagreement uses none.
        $groups = [];
        foreach ($rows as $i => $row) {
            if ($row['state'] === '') {
                $groups[$row['security_id'].'|'.$row['date']][] = $i;
            }
        }

        foreach ($groups as $members) {
            $first = $rows[$members[0]];
            $agree = array_reduce($members, static fn (bool $carry, int $i): bool => $carry && $rows[$i]['price']->equals($first['price']), true);

            if (! $agree) {
                $lines = Show::list(array_map(static fn (int $i): string => (string) $rows[$i]['line'], $members));

                foreach ($members as $i) {
                    $rows[$i]['state'] = self::CONFLICT;
                    $rows[$i]['reason'] = sprintf('Lines %s give %s different prices on %s: none of them is used.', $lines, $first['symbol'], Show::shortDay($first['date']));
                }

                continue;
            }

            $had = $existing[$first['security_id']][$first['date']] ?? null;

            foreach ($members as $n => $i) {
                if ($n > 0) {
                    $rows[$i]['state'] = self::REPEAT;
                    $rows[$i]['reason'] = sprintf('The same as line %d: skipped.', $first['line']);

                    continue;
                }

                $rows[$i]['state'] = $had === null ? self::ADD : ($had['price']->equals($first['price']) ? self::SAME : self::REPLACE);
                $rows[$i]['old'] = $had['price'] ?? null;
                $rows[$i]['old_source'] = $had['source'] ?? null;
            }
        }

        return new self(array_values($rows));
    }

    /** @return array<string, int> how many rows end in each state */
    public function counts(): array
    {
        $counts = array_fill_keys([self::ADD, self::REPLACE, self::SAME, self::UNKNOWN, self::UNREADABLE, self::REPEAT, self::CONFLICT], 0);

        foreach ($this->rows as $row) {
            $counts[$row['state']]++;
        }

        return $counts;
    }

    /**
     * What applying the file writes: one row per security and day.
     *
     * @return list<array{security_id: int, date: string, price: Price}>
     */
    public function toApply(): array
    {
        $apply = [];

        foreach ($this->rows as $row) {
            if (in_array($row['state'], [self::ADD, self::REPLACE], true)) {
                $apply[] = ['security_id' => (int) $row['security_id'], 'date' => (string) $row['date'], 'price' => $row['price']];
            }
        }

        return $apply;
    }

    /**
     * The unknown symbols, each with its lines.
     *
     * @return array<string, list<int>>
     */
    public function unknown(): array
    {
        $unknown = [];

        foreach ($this->rows as $row) {
            if ($row['state'] === self::UNKNOWN && ! ($row['other_days'] ?? false)) {
                $unknown[$row['symbol']][] = $row['line'];
            }
        }

        return $unknown;
    }

    /**
     * The symbols Keep has on other days than their rows' (a symbol changed
     * since, or not yet), by symbol, with their lines.
     *
     * @return array<string, list<int>>
     */
    public function onOtherDays(): array
    {
        $other = [];

        foreach ($this->rows as $row) {
            if ($row['state'] === self::UNKNOWN && ($row['other_days'] ?? false)) {
                $other[$row['symbol']][] = $row['line'];
            }
        }

        return $other;
    }

    /**
     * The rows the preview shows: the first few as they are, then every row
     * that isn't simply added or the same.
     *
     * @return list<array<string, mixed>>
     */
    public function shown(int $first = 8): array
    {
        $shown = [];

        foreach ($this->rows as $n => $row) {
            if ($n < $first || ! in_array($row['state'], [self::ADD, self::SAME], true)) {
                $shown[] = $row;
            }
        }

        return $shown;
    }

    /**
     * How many prices each security gets from the file, and the month ends
     * between its first and last price that the file gives no price in (a
     * day valued there uses the latest price before it). Every security is
     * listed; one with no row says so.
     *
     * @return list<array{security_id: int, symbol: string, count: int, missing_months: list<string>, priced_before: bool}>
     */
    public function bySecurity(): array
    {
        $days = [];
        foreach ($this->rows as $row) {
            if (in_array($row['state'], [self::ADD, self::REPLACE, self::SAME], true)) {
                $days[(int) $row['security_id']][] = (string) $row['date'];
            }
        }

        $symbols = new SymbolsOnDays;
        $priced = DB::table('security_prices')->distinct()->pluck('security_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $list = [];

        foreach (DisplayOrder::securities(DB::table('securities')->get(['id', 'symbol'])) as $security) {
            $id = (int) $security->id;
            $dates = $days[$id] ?? [];
            sort($dates);
            $months = array_unique(array_map(static fn (string $d): string => substr($d, 0, 7), $dates));
            $missing = [];

            if ($dates !== []) {
                for ($month = substr($dates[0], 0, 7); $month <= substr(end($dates), 0, 7); $month = DateOnly::parse($month.'-01')->addMonthNoOverflow()->format('Y-m')) {
                    if (! in_array($month, $months, true)) {
                        $missing[] = $month;
                    }
                }
            }

            $list[] = [
                'security_id' => $id,
                'symbol' => $dates === [] ? (string) $security->symbol : $symbols->symbolOn($id, end($dates)),
                'count' => count($dates),
                'missing_months' => $missing,
                'priced_before' => in_array($id, $priced, true),
            ];
        }

        return $list;
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function date(string $text, PriceFileColumns $columns): array
    {
        if ($text === '') {
            return [null, 'There is no date.'];
        }

        [$date, $shaped] = $columns->dateFormat->read($text);

        if ($date !== null) {
            return [$date, null];
        }

        return [null, $shaped ? "The date {$text} is not a real date." : "\"{$text}\" is not a date written as {$columns->dateFormat->value}, like the other dates."];
    }

    /** @return array{0: Price|null, 1: string|null} */
    public static function price(string $text, string $decimalMark): array
    {
        if ($text === '') {
            return [null, 'There is no price.'];
        }

        [$number, $problem] = Numbers::read($text, $decimalMark);

        if ($number === null) {
            return [null, $problem ?? "\"{$text}\" is not a price."];
        }

        if ($number->isNegative()) {
            return [null, "\"{$text}\" is below zero. A price is zero or more."];
        }

        try {
            return [Price::of($number), null];
        } catch (AmountException $e) {
            return [null, $e->getMessage()];
        }
    }
}
