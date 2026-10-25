<?php

namespace App\Balances;

use App\Accounts\AccountKind;
use App\Categories\CategoryKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Balances and totals (plan item 9), worked out from the stored amounts with
 * exact math.
 *
 * - An account's balance on a day is its opening balance plus every
 *   transaction up to and including that day: "on a date" runs to the end of
 *   the day (mockup question KM21). Before the opening date there is no
 *   balance to give, so the answer is null.
 * - Home adds up the accounts that are not archived: cash is checking,
 *   savings and cash; credit cards are the cards; what you own less what you
 *   owe is every plus balance less every minus balance.
 * - A month's money in and out by category leaves transfers out (mockup
 *   question KM1) and counts a refund against its own category: a plus amount
 *   in a money-out category lowers that category's money out instead of
 *   counting as money in (KM17). Uncategorized money is shown on its own
 *   line, on the side its sign says.
 *
 * The sums run in the database on whole numbers of cents, which every engine
 * adds exactly.
 */
final class Balances
{
    /**
     * An account's balance at the end of a day, or null before its opening date.
     */
    public function on(Account $account, DateTimeInterface|string $day): ?Money
    {
        $day = DateOnly::text($day);

        if ($day < $account->opening_date->format('Y-m-d')) {
            return null;
        }

        $sum = Transaction::query()->where('account_id', $account->id)->where('date', '<=', $day)->sum('amount_minor');

        return $account->openingBalance()->plus(self::cents($sum));
    }

    /** An account's balance with every transaction it has, whatever its date. */
    public function current(Account $account): Money
    {
        $sum = Transaction::query()->where('account_id', $account->id)->sum('amount_minor');

        return $account->openingBalance()->plus(self::cents($sum));
    }

    /**
     * Every account's balance at the end of a day, by account id, in one query.
     * Accounts whose opening date is after the day are left out.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<int, Money>
     */
    public function allOn(Collection $accounts, DateTimeInterface|string $day): array
    {
        $day = DateOnly::text($day);
        $sums = Transaction::query()
            ->whereIn('account_id', $accounts->modelKeys())
            ->where('date', '<=', $day)
            ->groupBy('account_id')
            ->selectRaw('account_id, sum(amount_minor) as total')
            ->pluck('total', 'account_id');

        $balances = [];

        foreach ($accounts as $account) {
            if ($day >= $account->opening_date->format('Y-m-d')) {
                $balances[$account->id] = $account->openingBalance()->plus(self::cents($sums[$account->id] ?? 0));
            }
        }

        return $balances;
    }

    /** Home's figures on a day (normally today), for the accounts that are not archived. */
    public function home(DateTimeInterface|string $day): HomeTotals
    {
        $accounts = Account::query()->active()->orderBy('id')->get();
        $balances = $this->allOn($accounts, $day);

        $groups = [
            'Checking, savings and cash' => [AccountKind::Checking, AccountKind::Savings, AccountKind::Cash],
            'Credit cards' => [AccountKind::Credit],
            'Loans' => [AccountKind::Loan],
            'Other' => [AccountKind::Other],
        ];

        $cash = Money::zero();
        $credit = Money::zero();
        $own = Money::zero();
        $owe = Money::zero();
        $cardsOwed = 0;
        $listed = [];

        foreach ($groups as $label => $kinds) {
            $members = $accounts->filter(fn (Account $a): bool => in_array($a->kind, $kinds, true) && isset($balances[$a->id]));

            if ($members->isEmpty()) {
                continue;
            }

            $rows = $members->map(fn (Account $a): array => ['account' => $a, 'balance' => $balances[$a->id]])->values()->all();
            $listed[] = new BalanceGroup($label, $rows, Money::sum(array_column($rows, 'balance')));
        }

        foreach ($accounts as $account) {
            $balance = $balances[$account->id] ?? null;

            if ($balance === null) {
                continue;
            }

            if ($account->kind->isCash()) {
                $cash = $cash->plus($balance);
            }

            if ($account->kind === AccountKind::Credit) {
                $credit = $credit->plus($balance);
                $cardsOwed += $balance->isNegative() ? 1 : 0;
            }

            if ($balance->isPositive()) {
                $own = $own->plus($balance);
            } elseif ($balance->isNegative()) {
                $owe = $owe->plus($balance->negated());
            }
        }

        return new HomeTotals($listed, $cash, $credit, $own, $owe, $own->minus($owe), $cardsOwed, $this->needCategory());
    }

    /**
     * The Accounts page: the accounts that are not archived, by kind, with a
     * subtotal per kind.
     *
     * @return list<BalanceGroup>
     */
    public function byKind(DateTimeInterface|string $day): array
    {
        $accounts = Account::query()->active()->orderBy('id')->get();
        $balances = $this->allOn($accounts, $day);
        $groups = [];

        foreach (AccountKind::cases() as $kind) {
            $rows = $accounts
                ->filter(fn (Account $a): bool => $a->kind === $kind && isset($balances[$a->id]))
                ->map(fn (Account $a): array => ['account' => $a, 'balance' => $balances[$a->id]])
                ->values()
                ->all();

            if ($rows !== []) {
                $groups[] = new BalanceGroup($kind->plural(), $rows, Money::sum(array_column($rows, 'balance')));
            }
        }

        return $groups;
    }

    /**
     * How many transactions need a category: those with none that are not
     * transfers, in accounts that are not archived.
     */
    public function needCategory(): int
    {
        return Transaction::query()
            ->whereNull('category_id')
            ->whereNull('transfer_peer_id')
            ->whereIn('account_id', Account::query()->active()->select('id'))
            ->count();
    }

    /**
     * One account's money in and money out in a month, transfers included,
     * as its own page shows them.
     *
     * @return array{in: Money, out: Money}
     */
    public function accountMonth(Account $account, int $year, int $month): array
    {
        [$first, $last] = self::month($year, $month);
        $row = Transaction::query()
            ->where('account_id', $account->id)
            ->whereBetween('date', [$first, $last])
            ->selectRaw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when amount_minor < 0 then amount_minor else 0 end) as money_out')
            ->first();

        return ['in' => self::cents($row?->money_in), 'out' => self::cents($row?->money_out)];
    }

    /**
     * Spending's month: money in and out by category, transfers left out,
     * refunds lowering their own category. Limited to one account when one
     * is given; otherwise every account that is not archived.
     */
    public function spendingMonth(int $year, int $month, ?Account $account = null): SpendingMonth
    {
        [$first, $last] = self::month($year, $month);

        $base = Transaction::query()
            ->whereBetween('date', [$first, $last])
            ->whereNull('transfer_peer_id')
            ->when(
                $account !== null,
                fn ($query) => $query->where('account_id', $account->id),
                fn ($query) => $query->whereIn('account_id', Account::query()->active()->select('id')),
            );

        $byCategory = (clone $base)
            ->whereNotNull('category_id')
            ->groupBy('category_id')
            ->selectRaw('category_id, sum(amount_minor) as total')
            ->pluck('total', 'category_id');

        $uncategorized = (clone $base)
            ->whereNull('category_id')
            ->selectRaw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when amount_minor < 0 then amount_minor else 0 end) as money_out')
            ->first();

        $categories = Category::query()->with('group')->whereIn('id', $byCategory->keys())->get()->keyBy('id');
        $out = [];
        $in = [];

        foreach ($byCategory as $categoryId => $total) {
            $category = $categories[$categoryId];
            $net = self::cents($total);

            if ($category->kind === CategoryKind::Out) {
                $out[] = new CategoryTotal($category, $net->negated());
            } else {
                $in[] = new CategoryTotal($category, $net);
            }
        }

        $uncategorizedOut = self::cents($uncategorized?->money_out)->negated();
        $uncategorizedIn = self::cents($uncategorized?->money_in);

        if (! $uncategorizedOut->isZero()) {
            $out[] = new CategoryTotal(null, $uncategorizedOut);
        }

        if (! $uncategorizedIn->isZero()) {
            $in[] = new CategoryTotal(null, $uncategorizedIn);
        }

        $largestFirst = static fn (CategoryTotal $a, CategoryTotal $b): int => $b->amount->compareTo($a->amount) ?: strcmp($a->label(), $b->label());
        usort($out, $largestFirst);
        usort($in, $largestFirst);

        return new SpendingMonth($year, $month, $out, $in);
    }

    /**
     * An account's transactions, newest first, each with the balance after
     * it, as the account page lists them. Within a day the later-added one
     * comes first.
     *
     * @return list<array{transaction: Transaction, balance: Money}>
     */
    public function running(Account $account): array
    {
        $transactions = Transaction::query()
            ->where('account_id', $account->id)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $balance = $this->current($account);
        $rows = [];

        foreach ($transactions as $transaction) {
            $rows[] = ['transaction' => $transaction, 'balance' => $balance];
            $balance = $balance->minus($transaction->amount());
        }

        return $rows;
    }

    /**
     * A sum from the database as an amount. SQLite gives a whole number, MySQL
     * and MariaDB a decimal string; neither is ever a float here, because the
     * column holds whole cents.
     */
    public static function cents(mixed $sum): Money
    {
        if ($sum === null || $sum === '') {
            return Money::zero();
        }

        $text = (string) $sum;

        if (preg_match('/^(-?\d+)(?:\.0+)?$/', $text, $m) !== 1) {
            throw new \UnexpectedValueException("The database returned \"{$text}\" for a sum of cents.");
        }

        return Money::ofMinor(BigInteger::of($m[1]));
    }

    /** @return array{0: string, 1: string} the first and last day of a month */
    public static function month(int $year, int $month): array
    {
        $first = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');

        return [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d')];
    }
}
