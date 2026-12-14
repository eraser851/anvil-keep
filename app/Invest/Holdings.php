<?php

namespace App\Invest;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\Models\Account;
use App\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * What the investment accounts hold on a day, and what it is worth (Keep 0.5,
 * plan sections F and H, step 11; mockups YM1 to YM6): each holding's
 * quantity, its price and that price's day, its value, its open basis and its
 * unrealized gain in dollars and as a percentage, by account, with each
 * account's and every account's total.
 *
 * Nothing here works out a figure of its own. The open lots are the replay's
 * as they stood at the end of the day ({@see Lots::openOn()}); each holding's
 * figures are {@see HoldingValue::of()} with the latest stored price on or
 * before the day ({@see Prices::history()}); the totals of basis, gain and
 * percent are {@see UnrealizedTotal::of()}, which leaves out a holding whose
 * basis is missing. The value column's total adds every holding's value,
 * that one's included (mockup holdings-basis-missing: "left out of the basis
 * and gain"), and an account's value is its cash on the day plus that total.
 * Money is rounded once, half up, to the cent, inside HoldingValue.
 */
final class Holdings
{
    public function __construct(
        private readonly Lots $lots,
        private readonly Prices $prices,
        private readonly Balances $balances,
    ) {}

    /**
     * The investment accounts (one, or all) on a day.
     *
     * @return array{
     *   date: string,
     *   accounts: list<array{account: Account, cash: Money, holdings: list<array{security_id: int, symbol: string, name: string, type: SecurityType, retired: bool, value: HoldingValue}>, value: Money, total: UnrealizedTotal, account_value: Money}>,
     *   value: Money,
     *   total: UnrealizedTotal,
     *   cash: Money,
     * }
     */
    public function on(string $date, ?int $accountId = null): array
    {
        $result = $this->lots->openOn($date);
        $history = $this->prices->history();
        $securities = DB::table('securities')->get(['id', 'type', 'scale', 'retired_at'])->keyBy('id');
        $byAccount = [];

        foreach ($result->openLots() as $lots) {
            $first = $lots[0];
            $byAccount[(int) $first->accountId][(int) $first->securityId] = $lots;
        }

        $rows = [];
        $all = [];
        $allValue = Money::zero();
        $allCash = Money::zero();

        foreach (self::accounts() as $account) {
            if ($accountId !== null && $account->id !== $accountId) {
                continue;
            }

            $held = $byAccount[$account->id] ?? [];

            // An account opened after the day, or archived and holding nothing then, isn't listed.
            if ($account->opening_date->format('Y-m-d') > $date || ($held === [] && $account->archived_at !== null)) {
                continue;
            }

            $holdings = [];
            foreach ($held as $securityId => $lots) {
                $security = $securities[$securityId];
                $value = HoldingValue::of($lots, (int) $security->scale, $history->on($securityId, $date), $date);

                if (! $value->quantity->isPositive()) {
                    continue;
                }

                $names = Securities::namesOn($securityId, $date);
                $holdings[] = [
                    'security_id' => $securityId,
                    'symbol' => $names['symbol'],
                    'name' => $names['name'],
                    'type' => SecurityType::from((string) $security->type),
                    'retired' => $security->retired_at !== null,
                    'value' => $value,
                ];
            }

            usort($holdings, static fn (array $a, array $b): int => [$a['symbol'], $a['security_id']] <=> [$b['symbol'], $b['security_id']]);

            $values = array_column($holdings, 'value');
            $value = array_reduce($values, static fn (Money $sum, HoldingValue $h): Money => $sum->plus($h->value), Money::zero());
            $cash = $this->balances->on($account, $date) ?? Money::zero();
            $rows[] = [
                'account' => $account,
                'cash' => $cash,
                'holdings' => $holdings,
                'value' => $value,
                'total' => UnrealizedTotal::of($values),
                'account_value' => $cash->plus($value),
            ];

            array_push($all, ...$values);
            $allValue = $allValue->plus($value);
            $allCash = $allCash->plus($cash);
        }

        return ['date' => $date, 'accounts' => $rows, 'value' => $allValue, 'total' => UnrealizedTotal::of($all), 'cash' => $allCash];
    }

    /**
     * Value by type on the day (plan section H, "Allocation"; December 13):
     * stocks; funds, with exchange-traded funds counted as funds; bonds;
     * crypto; other, only when there is some; and the investment accounts'
     * cash as its own row. Each with its share of the whole, half up to one
     * decimal. No target and no suggestion.
     *
     * @param  array{accounts: list<array<string, mixed>>, value: Money, cash: Money}  $on  what on() returned
     * @return array{rows: list<array{label: string, value: Money, percent: ?string}>, total: Money}
     */
    public static function allocation(array $on): array
    {
        $groups = ['stocks' => Money::zero(), 'funds' => Money::zero(), 'bonds' => Money::zero(), 'crypto' => Money::zero(), 'other' => Money::zero()];

        foreach ($on['accounts'] as $row) {
            foreach ($row['holdings'] as $h) {
                $group = match ($h['type']) {
                    SecurityType::Stock => 'stocks',
                    SecurityType::Fund, SecurityType::Etf => 'funds',
                    SecurityType::Bond => 'bonds',
                    SecurityType::Crypto => 'crypto',
                    SecurityType::Other => 'other',
                };
                $groups[$group] = $groups[$group]->plus($h['value']->value);
            }
        }

        $total = $on['value']->plus($on['cash']);
        $labels = ['stocks' => 'Stocks', 'funds' => 'Funds, with exchange-traded funds', 'bonds' => 'Bonds', 'crypto' => 'Crypto', 'other' => 'Other'];
        $rows = [];

        foreach ($labels as $key => $label) {
            if ($key === 'other' && $groups['other']->isZero()) {
                continue;
            }

            $rows[] = ['label' => $label, 'value' => $groups[$key], 'percent' => self::share($groups[$key], $total)];
        }

        $rows[] = ['label' => 'Cash in the investment accounts', 'value' => $on['cash'], 'percent' => self::share($on['cash'], $total)];

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The investment accounts, in the order the account form lists their
     * kinds (Brokerage, Retirement, Crypto exchange, Crypto wallet), then by
     * name.
     *
     * @return list<Account>
     */
    public static function accounts(): array
    {
        $order = array_flip(array_map(static fn (AccountKind $k): string => $k->value, AccountKind::investment()));
        $accounts = Account::query()->get()->filter(fn (Account $a): bool => $a->kind->isInvestment())->all();
        // In PHP, so the order is the same on every engine (DisplayOrder).
        usort($accounts, static fn (Account $a, Account $b): int => ($order[$a->kind->value] <=> $order[$b->kind->value]) ?: DisplayOrder::accountCompare($a, $b));

        return $accounts;
    }

    /** A part of a whole as a percentage, half up to one decimal ("8.2"); null when the whole is zero. */
    private static function share(Money $part, Money $whole): ?string
    {
        // The same arithmetic as a gain over its basis: part ÷ whole × 100, half up to one decimal.
        return HoldingValue::percent($part, $whole);
    }
}
