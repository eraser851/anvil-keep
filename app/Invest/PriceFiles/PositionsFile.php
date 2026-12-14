<?php

namespace App\Invest\PriceFiles;

use App\Imports\Csv\CsvFile;
use App\Invest\Lots;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SymbolsOnDays;
use App\Money\AmountException;
use App\Money\Price;
use App\Money\Quantity;
use App\Support\Show;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * A broker's positions (or holdings) file, read for one account on one day
 * (Keep 0.5, plan section F): the symbol, the quantity, and the price or the
 * value on each row. It does two things, and only two:
 *
 * - it SETS PRICES: each row's price for that day (from the price column, or
 *   worked out as value ÷ quantity, half up to 12 decimal places, when the
 *   row has only a value), as a price file would: added, replacing a
 *   different one, or the same and changing nothing;
 * - it CHECKS QUANTITIES against what Keep's lots hold in that account at the
 *   end of that day, and lists every difference ("Keep has 165.198708 MWIDX,
 *   the file 165.512300"), including a holding Keep has that the file has no
 *   row for. It NEVER changes an activity or a lot to match.
 *
 * A row is matched to a security by the symbol it had on the file's day. A
 * symbol on several rows (a broker that splits a holding by type) is checked
 * on the rows' total; their prices must agree, or none is set. A row whose
 * symbol Keep doesn't know is listed and skipped; a row that can't be read is
 * listed with the reason.
 */
final class PositionsFile
{
    public const SAME = 'same';

    public const DIFFERS = 'differs';

    public const UNKNOWN = 'unknown';

    public const UNREADABLE = 'unreadable';

    /**
     * @param  list<array<string, mixed>>  $positions  one per security in the file: lines, symbol, security_id, name, file quantity, Keep's quantity, check, price and its state
     * @param  list<array<string, mixed>>  $skipped  rows of unknown symbols and unreadable rows: line, symbol, state, reason
     * @param  list<array{security_id: int, symbol: string, name: string, quantity: Quantity}>  $missing  what Keep holds that the file has no row for
     * @param  list<string>  $notes  symbol changes the matching went by
     */
    private function __construct(
        public readonly string $date,
        public readonly array $positions,
        public readonly array $skipped,
        public readonly array $missing,
        public readonly array $notes,
    ) {}

    public static function read(CsvFile $file, PriceFileColumns $columns, int $accountId, string $date): self
    {
        $names = $file->columnNames();
        $index = array_flip($names);
        $symbols = new SymbolsOnDays;
        $existing = app(Prices::class)->existing();
        $held = app(Lots::class)->heldOn($accountId, $date);
        $securities = DB::table('securities')->get(['id', 'name', 'scale'])->keyBy('id');
        $groups = [];
        $skipped = [];

        foreach ($file->dataRows() as $line => $cells) {
            $cell = static fn (?string $column): string => $column === null ? '' : trim((string) ($cells[$index[$column]] ?? ''));
            $symbol = mb_strtoupper($cell($columns->symbol));
            $quantityText = $cell($columns->quantity);
            $skip = static function (string $state, string $reason) use (&$skipped, $line, $symbol, $quantityText): void {
                $skipped[] = ['line' => (int) $line, 'symbol' => $symbol, 'quantity_text' => $quantityText, 'state' => $state, 'reason' => $reason];
            };

            if ($symbol === '') {
                $skip(self::UNREADABLE, 'There is no symbol.');

                continue;
            }

            [$quantity, $problem] = Numbers::read($quantityText, $columns->decimalMark);

            if ($quantity === null) {
                $skip(self::UNREADABLE, $problem ?? 'There is no quantity.');

                continue;
            }

            if ($quantity->isNegative()) {
                $skip(self::UNREADABLE, "The quantity {$quantityText} is below zero. Keep's lots hold nothing below zero, so it can't be checked.");

                continue;
            }

            [$price, $from, $problem] = self::price($cell($columns->price), $cell($columns->value), $quantity, $columns->decimalMark);

            if ($problem !== null) {
                $skip(self::UNREADABLE, $problem);

                continue;
            }

            $securityId = $symbols->find($symbol, $date);

            if ($securityId === null) {
                $skip(self::UNKNOWN, sprintf('%s isn\'t a security in Keep on %s: its quantity isn\'t checked and its price is skipped.', $symbol, Show::shortDay($date)));

                continue;
            }

            $groups[$securityId][] = ['line' => (int) $line, 'symbol' => $symbol, 'quantity' => $quantity, 'quantity_text' => $quantityText, 'price' => $price, 'from' => $from];
        }

        $positions = [];

        foreach ($groups as $securityId => $rows) {
            $security = $securities[$securityId];
            $total = array_reduce($rows, static fn (BigDecimal $sum, array $r): BigDecimal => $sum->plus($r['quantity']), BigDecimal::zero());
            $keep = $held[$securityId] ?? Quantity::zero((int) $security->scale);
            $prices = array_values(array_filter(array_map(static fn (array $r): ?Price => $r['price'], $rows)));
            $agree = array_reduce($prices, static fn (bool $carry, Price $p): bool => $carry && $p->equals($prices[0]), true);
            $price = $prices === [] || ! $agree ? null : $prices[0];
            $from = $price === null ? null : (array_values(array_filter($rows, static fn (array $r): bool => $r['price'] !== null))[0]['from']);
            $had = $existing[$securityId][$date] ?? null;

            $positions[] = [
                'lines' => array_column($rows, 'line'),
                'symbol' => $rows[0]['symbol'],
                'security_id' => $securityId,
                'name' => (string) $security->name,
                'scale' => (int) $security->scale,
                'file_quantity' => count($rows) === 1 ? self::plainQuantity($rows[0]['quantity']) : self::plainQuantity($total),
                'keep_quantity' => $keep,
                'check' => $total->compareTo($keep->decimal()) === 0 ? self::SAME : self::DIFFERS,
                'price' => $price,
                'price_from' => $from,
                'price_note' => match (true) {
                    ! $agree => sprintf('Lines %s give different prices: none is set.', Show::list(array_map('strval', array_column($rows, 'line')))),
                    $price === null => 'None: no price in the row',
                    default => null,
                },
                'price_state' => $price === null ? null : ($had === null ? PriceFile::ADD : ($had['price']->equals($price) ? PriceFile::SAME : PriceFile::REPLACE)),
                'old' => $had['price'] ?? null,
            ];
        }

        $missing = [];
        foreach ($held as $securityId => $quantity) {
            if (! isset($groups[$securityId])) {
                $missing[] = ['security_id' => $securityId, 'symbol' => $symbols->symbolOn($securityId, $date), 'name' => (string) ($securities[$securityId]->name ?? ''), 'quantity' => $quantity];
            }
        }

        $notes = [];
        foreach (array_keys($groups) as $securityId) {
            foreach (Securities::symbolChanges($securityId) as $change) {
                if (substr((string) $change->date, 0, 10) <= $date) {
                    $notes[] = sprintf('%s is the symbol since %s (it was %s); Keep matches a row by the symbol on the file\'s day.', $change->new_symbol, Show::shortDay($change->date), $change->old_symbol);
                }
            }
        }

        return new self($date, $positions, $skipped, $missing, $notes);
    }

    /** @return list<array<string, mixed>> the positions whose quantity differs from Keep's */
    public function differences(): array
    {
        return array_values(array_filter($this->positions, static fn (array $p): bool => $p['check'] === self::DIFFERS));
    }

    /**
     * The prices the file sets: one per security, for the file's day.
     *
     * @return list<array{security_id: int, date: string, price: Price}>
     */
    public function toApply(): array
    {
        $apply = [];

        foreach ($this->positions as $p) {
            if ($p['price'] !== null && $p['price_state'] !== PriceFile::SAME) {
                $apply[] = ['security_id' => (int) $p['security_id'], 'date' => $this->date, 'price' => $p['price']];
            }
        }

        return $apply;
    }

    /** How many rows have a price to set (the same ones included). */
    public function priced(): int
    {
        return count(array_filter($this->positions, static fn (array $p): bool => $p['price'] !== null));
    }

    /** How many of those change a price. */
    public function changing(): int
    {
        return count($this->toApply());
    }

    /**
     * A row's price: from the price column, or value ÷ quantity, half up to
     * 12 decimal places, when it has only a value.
     *
     * @return array{0: Price|null, 1: string|null, 2: string|null} the price, where it came from ("price" or "value"), and a reason it can't be read
     */
    private static function price(string $priceText, string $valueText, BigDecimal $quantity, string $mark): array
    {
        if ($priceText !== '') {
            [$price, $problem] = PriceFile::price($priceText, $mark);

            return [$price, $price === null ? null : 'price', $problem];
        }

        if ($valueText === '') {
            return [null, null, null];
        }

        [$value, $problem] = Numbers::read($valueText, $mark);

        if ($value === null) {
            return [null, null, $problem];
        }

        if ($value->isNegative()) {
            return [null, null, "The value {$valueText} is below zero."];
        }

        if ($quantity->isZero()) {
            return [null, null, null];
        }

        try {
            return [Price::of($value->dividedBy($quantity, Price::SCALE, RoundingMode::HalfUp)), 'value', null];
        } catch (AmountException $e) {
            return [null, null, $e->getMessage()];
        }
    }

    /** A file's quantity as it reads, without trailing zeros past what it wrote ("40", "165.512300"). */
    private static function plainQuantity(BigDecimal $quantity): string
    {
        return (string) $quantity;
    }
}
