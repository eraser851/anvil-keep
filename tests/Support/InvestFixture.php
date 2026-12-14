<?php

namespace Tests\Support;

use App\Invest\Activity;
use App\Invest\ActivityKind;
use App\Invest\ActivityService;
use App\Invest\LotMethod;
use App\Invest\PriceHistory;
use App\Invest\Replay;
use App\Money\Price;
use App\Money\Quantity;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Keep 0.5's fixture extension (tests/Support/HouseholdInvest: invest.json,
 * its sample price file, and expected.json, worked out without Keep's code by
 * expectations.php), read for Keep's own investment code.
 *
 * In memory (activities(), scales(), methods(), prices()) the fixture's own
 * keys are the ids: an activity by its id ("a01"), an account by its key
 * ("brk"), a security by its first symbol ("LNTN", renamed LNMG later), as
 * expected.json names them. insert() writes the same into Keep's tables
 * (accounts, securities, investment_activities, lot_picks, holding_methods)
 * and returns the database ids for those keys. The activities are inserted in
 * invest.json's order, which is the order they were entered: the replay's
 * last tie-break on one day.
 */
final class InvestFixture
{
    private const FOLDER = 'tests/Support/HouseholdInvest';

    /** @return array<string, mixed> */
    public static function invest(): array
    {
        return self::json('invest.json');
    }

    /** @return array<string, mixed> */
    public static function expected(): array
    {
        return self::json('expected.json');
    }

    /** @return array<string, int> each security's scale, by its first symbol */
    public static function scales(): array
    {
        return array_column(self::invest()['securities'], 'scale', 'symbol');
    }

    /** @return array<string, LotMethod> */
    public static function methods(): array
    {
        $methods = [];

        foreach (self::invest()['methods'] as $m) {
            $methods[Replay::key($m['account'], $m['symbol'])] = LotMethod::from($m['method']);
        }

        return $methods;
    }

    /** @return array<string, bool> each account's tax-advantaged tick, by its key */
    public static function taxAdvantaged(): array
    {
        $ticks = [];

        foreach ([...self::invest()['new_accounts'], ...self::invest()['changed_accounts']] as $a) {
            $ticks[$a['key']] = (bool) $a['tax_advantaged'];
        }

        return $ticks;
    }

    /**
     * The activities, in the order entered, as the replay reads them.
     *
     * @param  string|null  $through  only those dated on or before this day
     * @return list<Activity>
     */
    public static function activities(?string $through = null): array
    {
        $list = [];

        foreach (self::invest()['activities'] as $a) {
            if ($through !== null && $a['date'] > $through) {
                continue;
            }

            $list[] = self::activity($a);
        }

        return $list;
    }

    /** The month-end prices of samples/prices.csv; the symbol Keep doesn't know is skipped. */
    public static function prices(): PriceHistory
    {
        $prices = new PriceHistory;
        $scales = self::scales();

        foreach (self::priceRows() as [$date, $symbol, $price]) {
            if (isset($scales[$symbol])) {
                $prices->add($symbol, $date, Price::of($price));
            }
        }

        return $prices;
    }

    /** @return list<array{0: string, 1: string, 2: string}> date, symbol, price */
    public static function priceRows(): array
    {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', (string) file_get_contents(base_path(self::FOLDER.'/samples/prices.csv')))), static fn (string $l): bool => $l !== ''));
        array_shift($lines);

        return array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
    }

    /**
     * Write the fixture's accounts, securities, lot methods, activities and
     * picks into Keep's tables. The accounts are bare rows (the 0.5 account
     * kinds and their screens come in later steps); the HSA is one of them,
     * already of the retirement kind.
     *
     * @return array{accounts: array<string, int>, securities: array<string, int>, activities: array<string, int>}
     */
    public static function insert(): array
    {
        $invest = self::invest();
        $at = '2026-10-24 09:00:00';
        $ids = ['accounts' => [], 'securities' => [], 'activities' => []];

        foreach ($invest['new_accounts'] as $a) {
            $ids['accounts'][$a['key']] = (int) DB::table('accounts')->insertGetId([
                'name' => $a['name'], 'kind' => $a['kind'], 'opening_balance_minor' => $a['opening_cash'], 'opening_date' => $a['opened'],
                'institution' => $a['institution'], 'tax_advantaged' => $a['tax_advantaged'], 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        foreach ($invest['changed_accounts'] as $a) {
            $ids['accounts'][$a['key']] = (int) DB::table('accounts')->insertGetId([
                'name' => 'Health savings (HSA)', 'kind' => $a['kind'], 'opening_balance_minor' => 0, 'opening_date' => '2025-10-31',
                'tax_advantaged' => $a['tax_advantaged'], 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        foreach ($invest['securities'] as $s) {
            $ids['securities'][$s['symbol']] = (int) DB::table('securities')->insertGetId([
                'symbol' => $s['symbol'], 'name' => $s['name'], 'type' => $s['type'], 'scale' => $s['scale'], 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        foreach ($invest['methods'] as $m) {
            DB::table('holding_methods')->insert([
                'account_id' => $ids['accounts'][$m['account']], 'security_id' => $ids['securities'][$m['symbol']], 'method' => $m['method'],
                'fixed_at' => null, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        // Ids first, so each transfer can name its other half.
        foreach ($invest['activities'] as $a) {
            $ids['activities'][$a['id']] = (int) DB::table('investment_activities')->insertGetId([
                'account_id' => $ids['accounts'][$a['account']], 'kind' => $a['kind'], 'date' => $a['date'], 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        foreach ($invest['activities'] as $a) {
            $activity = self::activity($a);
            DB::table('investment_activities')->where('id', $ids['activities'][$a['id']])->update(self::fields($a, $ids) + [
                'peer_activity_id' => $activity->peerActivityId === null ? null : $ids['activities'][$activity->peerActivityId],
            ]);

            foreach ($activity->picks ?? [] as $pick) {
                DB::table('lot_picks')->insert([
                    'sale_activity_id' => $ids['activities'][$a['id']], 'origin_activity_id' => $ids['activities'][$pick['origin']],
                    'quantity' => $pick['quantity'], 'created_at' => $at, 'updated_at' => $at,
                ]);
            }
        }

        return $ids;
    }

    /**
     * One of invest.json's activities as the columns of investment_activities
     * (all but its id, its transfer's other half and the timestamps), with
     * Keep's ids for the fixture's keys, as insert() returns them.
     *
     * @param  array<string, mixed>  $a
     * @param  array{accounts: array<string, int>, securities: array<string, int>}  $ids
     * @return array<string, mixed>
     */
    public static function fields(array $a, array $ids): array
    {
        $activity = self::activity($a);
        $security = static fn (int|string|null $key): ?int => $key === null ? null : $ids['securities'][$key];

        return [
            'account_id' => $ids['accounts'][$a['account']],
            'kind' => $a['kind'],
            'date' => $a['date'],
            'security_id' => $security($activity->securityId),
            'acquired_on' => $activity->acquiredOn,
            'quantity' => $activity->quantity,
            'price' => isset($a['price']) ? Price::of($a['price'])->toPlainString() : null,
            'amount_minor' => $activity->amountMinor,
            'fee_minor' => $activity->feeMinor,
            'basis_minor' => $activity->basisMinor,
            'basis_unknown' => $activity->basisUnknown,
            'ratio_new' => $activity->ratioNew,
            'ratio_old' => $activity->ratioOld,
            'other_account_id' => $activity->otherAccountId === null ? null : $ids['accounts'][$activity->otherAccountId],
            'other_security_id' => $security($activity->otherSecurityId),
            'other_quantity' => $activity->otherQuantity,
            'fee_quantity' => $activity->feeQuantity,
            'old_symbol' => $a['kind'] === 'symbol_change' ? $a['symbol'] : null,
            'new_symbol' => $a['new_symbol'] ?? null,
            'old_name' => $a['kind'] === 'symbol_change' ? self::securityName($a['symbol']) : null,
            'new_name' => $a['new_name'] ?? null,
            'memo' => $a['memo'] ?? null,
        ];
    }

    /**
     * The fixture's securities and lot methods written into Keep's tables,
     * for accounts made elsewhere (by keys, as invest.json names them).
     *
     * @param  array<string, int>  $accounts  Keep's account ids by the fixture's keys
     * @return array<string, int> Keep's security ids by the fixture's first symbols
     */
    public static function insertSecurities(array $accounts): array
    {
        $at = '2026-10-24 09:00:00';
        $ids = [];

        foreach (self::invest()['securities'] as $s) {
            $ids[$s['symbol']] = (int) DB::table('securities')->insertGetId([
                'symbol' => $s['symbol'], 'name' => $s['name'], 'type' => $s['type'], 'scale' => $s['scale'], 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        foreach (self::invest()['methods'] as $m) {
            DB::table('holding_methods')->insert([
                'account_id' => $accounts[$m['account']], 'security_id' => $ids[$m['symbol']], 'method' => $m['method'],
                'fixed_at' => null, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        return $ids;
    }

    /**
     * Every activity of invest.json, in the order entered, through Keep's own
     * path (App\Invest\ActivityService): each activity with its cash, the lots
     * worked out again after each. A transfer's two halves are added together
     * when the first is reached. A stand-alone fee takes the category
     * invest.json names; interest and dividends take theirs from their kind.
     *
     * @param  array{accounts: array<string, int>, securities: array<string, int>}  $ids
     * @return array<string, int> Keep's activity ids by the fixture's ids
     */
    public static function addThroughKeep(array $ids): array
    {
        $service = app(ActivityService::class);
        $invest = self::invest();
        $byId = array_column($invest['activities'], null, 'id');
        $made = [];

        foreach ($invest['activities'] as $a) {
            if (isset($made[$a['id']])) {
                continue;
            }

            $fields = self::fields($a, $ids);

            if (in_array($a['kind'], ['transfer_out', 'transfer_in'], true)) {
                $peer = $byId[$a['peer']];
                [$out, $in] = $a['kind'] === 'transfer_out' ? [$a, $peer] : [$peer, $a];
                [$made[$out['id']], $made[$in['id']]] = $service->addTransfer(self::fields($out, $ids), self::fields($in, $ids));

                continue;
            }

            $picks = isset($a['picks']) ? array_map(static fn (array $p): array => ['origin' => $made[$p['lot']], 'quantity' => $p['quantity']], $a['picks']) : null;
            $category = null;

            if ($a['kind'] === 'fee' && isset($a['category'])) {
                [$group, $name] = explode(" \u{203A} ", $a['category']);
                $category = (int) DB::table('categories')->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
                    ->where('category_groups.name', $group)->where('categories.name', $name)->value('categories.id');
            }

            $made[$a['id']] = $service->add($fields, $picks, $category);
        }

        return $made;
    }

    /** @param  array<string, mixed>  $a */
    private static function activity(array $a): Activity
    {
        $kind = ActivityKind::from($a['kind']);
        $scales = self::scales();
        // Quantities as Keep stores them: plain text at the security's scale.
        $text = static fn (?string $q, ?string $symbol): ?string => $q === null || $symbol === null ? null : Quantity::of($q, $scales[$symbol])->toPlainString();
        $symbol = $kind === ActivityKind::SymbolChange ? $a['symbol'] : ($a['symbol'] ?? null);

        return new Activity(
            id: $a['id'],
            accountId: $a['account'],
            kind: $kind,
            date: $a['date'],
            securityId: $symbol,
            quantity: $text($a['quantity'] ?? null, $symbol),
            amountMinor: match ($kind) {
                ActivityKind::Trade, ActivityKind::Received => $a['value'] ?? null,
                default => $a['amount'] ?? null,
            },
            feeMinor: match ($kind) {
                ActivityKind::TransferOut => $a['fee_value'] ?? null,
                ActivityKind::Buy, ActivityKind::Sell, ActivityKind::Trade => $a['fee'] ?? 0,
                default => null,
            },
            basisMinor: $kind === ActivityKind::Opening ? $a['basis'] : null,
            basisUnknown: $kind === ActivityKind::Opening && $a['basis'] === null,
            acquiredOn: $a['acquired'] ?? null,
            ratioNew: $a['ratio_new'] ?? null,
            ratioOld: $a['ratio_old'] ?? null,
            otherAccountId: $a['other_account'] ?? null,
            peerActivityId: $a['peer'] ?? null,
            otherSecurityId: $a['got_symbol'] ?? null,
            otherQuantity: $text($a['got_quantity'] ?? null, $a['got_symbol'] ?? null),
            feeQuantity: $text($a['fee_quantity'] ?? null, $symbol),
            picks: isset($a['picks']) ? array_map(static fn (array $p): array => ['origin' => $p['lot'], 'quantity' => $p['quantity']], $a['picks']) : null,
        );
    }

    private static function securityName(string $symbol): string
    {
        foreach (self::invest()['securities'] as $s) {
            if ($s['symbol'] === $symbol) {
                return $s['name'];
            }
        }

        throw new RuntimeException("No security {$symbol} in the fixture.");
    }

    /** @return array<string, mixed> */
    private static function json(string $file): array
    {
        return json_decode((string) file_get_contents(base_path(self::FOLDER.'/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }
}
