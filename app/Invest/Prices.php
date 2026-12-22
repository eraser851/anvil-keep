<?php

namespace App\Invest;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Money\Price;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Support\Facades\DB;

/**
 * Securities' prices (Keep 0.5, plan section F, decisions Y5, Y11 and Y13):
 * one price per security per day, typed by hand or set by a price file or a
 * positions file. Keep never looks a price up: it makes no network call.
 *
 * - A price is exact, up to 12 decimal places (App\Money\Price), stored as
 *   text with exactly 12, and never added up, compared or sorted in SQL.
 * - By hand: add (refused when that security already has a price that day:
 *   change that one instead), change (its day or its price; it becomes "by
 *   hand"), remove.
 * - From a file ({@see self::apply()}): a price for a day that has none is
 *   added; a different price for a day that has one replaces it, and the
 *   preview lists each one with the price it replaces; the same price
 *   changes nothing and keeps where it came from.
 * - Every change is in the security's history: one entry per price by hand,
 *   one entry per security for a file.
 *
 * A holding is valued at the latest price on or before the day
 * ({@see self::history()} and App\Invest\PriceHistory).
 */
final class Prices
{
    public const BY_HAND = 'by_hand';

    public const PRICE_CSV = 'price_csv';

    public const POSITIONS_CSV = 'positions_csv';

    public const SOURCES = [self::BY_HAND, self::PRICE_CSV, self::POSITIONS_CSV];

    /** "By hand", "Price file", "Positions file": where a price came from, as the pages say it. */
    public static function sourceLabel(?string $source): string
    {
        return match ($source) {
            self::BY_HAND => 'By hand',
            self::PRICE_CSV => 'Price file',
            self::POSITIONS_CSV => 'Positions file',
            default => '—',
        };
    }

    /** A price typed by hand. */
    public function add(int $securityId, string $date, Price $price): int
    {
        $date = DateOnly::text($date);
        $this->refuseTaken($securityId, $date, null);

        return DB::transaction(function () use ($securityId, $date, $price): int {
            $id = (int) DB::table('security_prices')->insertGetId([
                'security_id' => $securityId,
                'date' => $date,
                'price' => $price->toPlainString(),
                'source' => self::BY_HAND,
                'created_at' => self::now(),
                'updated_at' => self::now(),
            ]);
            History::record(Action::PRICE_ADDED, 'security', $securityId, null, ['date' => $date, 'price' => $price->toPlainString()]);

            return $id;
        });
    }

    /** A price changed by hand: its day, its price, or both. It is "by hand" afterwards. */
    public function change(int $priceId, string $date, Price $price): void
    {
        $date = DateOnly::text($date);

        Saving::run(function () use ($priceId, $date, $price): void {
            $row = $this->find($priceId);
            $this->refuseTaken((int) $row->security_id, $date, $priceId);
            $before = ['date' => substr((string) $row->date, 0, 10), 'price' => (string) $row->price];
            $after = ['date' => $date, 'price' => $price->toPlainString()];

            if ($before === $after) {
                return;
            }

            DB::table('security_prices')->where('id', $row->id)->update($after + ['source' => self::BY_HAND, 'updated_at' => self::now()]);
            History::record(Action::PRICE_CHANGED, 'security', (int) $row->security_id, $before, $after);
        });
    }

    public function remove(int $priceId): void
    {
        Saving::run(function () use ($priceId): void {
            $row = $this->find($priceId);
            DB::table('security_prices')->where('id', $row->id)->delete();
            History::record(Action::PRICE_REMOVED, 'security', (int) $row->security_id, ['date' => substr((string) $row->date, 0, 10), 'price' => (string) $row->price, 'source' => (string) $row->source], null);
        });
    }

    /**
     * Prices from a file, in one database transaction: each added, or
     * replacing a different price on its day, or left alone when it is the
     * same. One history entry per security.
     *
     * @param  list<array{security_id: int, date: string, price: Price}>  $rows  one per security and day
     * @return array{added: int, replaced: int, same: int}
     */
    public function apply(array $rows, string $source, string $fileName): array
    {
        if (! in_array($source, [self::PRICE_CSV, self::POSITIONS_CSV], true)) {
            throw new KeepException('Prices come from a price file or a positions file.');
        }

        return Saving::run(function () use ($rows, $source, $fileName): array {
            $existing = $this->existing();
            $counts = ['added' => 0, 'replaced' => 0, 'same' => 0];
            $bySecurity = [];

            foreach ($rows as $row) {
                $securityId = (int) $row['security_id'];
                $date = DateOnly::text($row['date']);
                $had = $existing[$securityId][$date] ?? null;

                if ($had !== null && $had['price']->equals($row['price'])) {
                    $counts['same']++;

                    continue;
                }

                if ($had === null) {
                    DB::table('security_prices')->insert([
                        'security_id' => $securityId, 'date' => $date, 'price' => $row['price']->toPlainString(), 'source' => $source,
                        'created_at' => self::now(), 'updated_at' => self::now(),
                    ]);
                    $counts['added']++;
                    $what = 'added';
                } else {
                    DB::table('security_prices')->where('id', $had['id'])->update(['price' => $row['price']->toPlainString(), 'source' => $source, 'updated_at' => self::now()]);
                    $counts['replaced']++;
                    $what = 'replaced';
                }

                $existing[$securityId][$date] = ['id' => $had['id'] ?? 0, 'price' => $row['price'], 'source' => $source];
                $bySecurity[$securityId] ??= ['added' => 0, 'replaced' => 0, 'first' => $date, 'last' => $date];
                $bySecurity[$securityId][$what]++;
                $bySecurity[$securityId]['first'] = min($bySecurity[$securityId]['first'], $date);
                $bySecurity[$securityId]['last'] = max($bySecurity[$securityId]['last'], $date);
            }

            foreach ($bySecurity as $securityId => $figures) {
                History::record(Action::PRICES_IMPORTED, 'security', $securityId, null, ['file_name' => mb_substr($fileName, 0, 255), 'source' => $source] + $figures);
            }

            return $counts;
        });
    }

    /**
     * Every stored price, by security and day.
     *
     * @return array<int, array<string, array{id: int, price: Price, source: string}>>
     */
    public function existing(): array
    {
        $all = [];

        foreach (DB::table('security_prices')->orderBy('security_id')->orderBy('date')->get(['id', 'security_id', 'date', 'price', 'source']) as $row) {
            $all[(int) $row->security_id][substr((string) $row->date, 0, 10)] = ['id' => (int) $row->id, 'price' => Price::of((string) $row->price), 'source' => (string) $row->source];
        }

        return $all;
    }

    /** Every stored price, by security id, for valuing holdings on a day. */
    public function history(): PriceHistory
    {
        $history = new PriceHistory;

        foreach ($this->existing() as $securityId => $days) {
            foreach ($days as $date => $row) {
                $history->add($securityId, $date, $row['price']);
            }
        }

        return $history;
    }

    /**
     * Each security's latest price, by security id: its day, price and source.
     *
     * @return array<int, array{id: int, date: string, price: Price, source: string}>
     */
    public function latest(): array
    {
        $latest = [];

        foreach ($this->existing() as $securityId => $days) {
            $date = array_key_last($days);
            $latest[$securityId] = ['date' => (string) $date] + $days[$date];
        }

        return $latest;
    }

    /**
     * One security's prices, oldest first.
     *
     * @return list<array{id: int, date: string, price: Price, source: string}>
     */
    public function of(int $securityId): array
    {
        $list = [];

        foreach ($this->existing()[$securityId] ?? [] as $date => $row) {
            $list[] = ['date' => (string) $date] + $row;
        }

        return $list;
    }

    /** One stored price, or a refusal when it is gone. */
    public function find(int $priceId): object
    {
        $row = DB::table('security_prices')->where('id', $priceId)->first();

        if ($row === null) {
            throw new KeepException('That price is no longer there. It may have been removed.');
        }

        return $row;
    }

    /** One price per security per day: refuse a day that already has one (other than the one being changed). */
    private function refuseTaken(int $securityId, string $date, ?int $exceptId): void
    {
        $other = DB::table('security_prices')->where('security_id', $securityId)->where('date', $date)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '<>', $exceptId))->first(['price']);

        if ($other !== null) {
            throw new KeepException(sprintf(
                '%s already has a price on %s, %s. A security has one price a day: change that one instead.',
                Securities::symbolOn($securityId, $date),
                Show::shortDay($date),
                Price::of((string) $other->price)->format(),
            ));
        }
    }

    private static function now(): string
    {
        return Clock::utc()->format('Y-m-d H:i:s');
    }
}
