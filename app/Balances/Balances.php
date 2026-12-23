<?php

namespace App\Balances;

use App\Accounts\AccountKind;
use App\Categories\CategoryKind;
use App\Invest\HoldingsValue;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\People\Whose;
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
 * - Home adds up the accounts that count on its day: those not archived,
 *   and an archived one before the day it closed (Keep 0.3, plan decision
 *   W3; today that is only the ones not archived). Cash is checking, savings
 *   and cash; credit cards are the cards; what you own less what you owe is
 *   every plus balance less every minus balance.
 * - Keep 0.5 (plan section F, step 12): on Home and the Accounts page an
 *   investment account's balance is its cash (the ledger, as on() gives it)
 *   plus its holdings' value on the day, at the latest prices on or before it
 *   (App\Invest\HoldingsValue); a tax-advantaged account counts fully.
 *   on(), current() and allOn() stay the cash ledger.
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
     * Home's groups of accounts, in order, each with its kinds; net worth over
     * time uses the same ones (Keep 0.3, W8).
     *
     * @var array<string, list<AccountKind>>
     */
    public const GROUPS = [
        'Checking, savings and cash' => [AccountKind::Checking, AccountKind::Savings, AccountKind::Cash],
        'Credit cards' => [AccountKind::Credit],
        'Loans' => [AccountKind::Loan],
        // Keep 0.5 (plan step 12): an investment account counts as its cash plus its
        // holdings' value on the day (App\Invest\HoldingsValue).
        'Investments' => [AccountKind::Brokerage, AccountKind::Retirement, AccountKind::CryptoExchange, AccountKind::CryptoWallet],
        'Other' => [AccountKind::Other],
    ];

    /** The group of Home that an account of this kind is in. */
    public static function groupOf(AccountKind $kind): string
    {
        foreach (self::GROUPS as $label => $kinds) {
            if (in_array($kind, $kinds, true)) {
                return $label;
            }
        }

        return 'Other';
    }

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

    /**
     * Home's figures on a day (normally today), for the accounts that count
     * on it: not archived, or archived and not yet closed on that day.
     * Everyone's, or one Whose choice's (Keep 0.7).
     */
    public function home(DateTimeInterface|string $day, ?Whose $whose = null): HomeTotals
    {
        $text = DateOnly::text($day);
        $whose ??= Whose::everyone();
        $accounts = $whose->accounts(Account::query())->orderBy('id')->get()->filter(fn (Account $a): bool => $a->countsOn($text))->values();
        [$balances, $parts] = $this->withHoldings($accounts, $this->allOn($accounts, $day), $text);

        $groups = self::GROUPS;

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

            $rows = $members->map(fn (Account $a): array => ['account' => $a, 'balance' => $balances[$a->id]] + ($parts[$a->id] ?? []))->values()->all();
            $listed[] = new BalanceGroup($label, $rows, Money::sum(array_column($rows, 'balance')));
        }

        $investments = Money::zero();
        $investmentAccounts = 0;

        foreach ($accounts as $account) {
            $balance = $balances[$account->id] ?? null;

            if ($balance === null) {
                continue;
            }

            if ($account->kind->isCash()) {
                $cash = $cash->plus($balance);
            }

            if ($account->kind->isInvestment()) {
                $investments = $investments->plus($balance);
                $investmentAccounts++;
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

        return new HomeTotals($listed, $cash, $credit, $own, $owe, $own->minus($owe), $cardsOwed, $this->needCategory($whose), $investments, $investmentAccounts);
    }

    /**
     * The Accounts page: the accounts that are not archived, by kind, with a
     * subtotal per kind.
     *
     * @return list<BalanceGroup>
     */
    public function byKind(DateTimeInterface|string $day, ?Whose $whose = null): array
    {
        $accounts = ($whose ?? Whose::everyone())->accounts(Account::query())->active()->orderBy('id')->get();
        [$balances, $parts] = $this->withHoldings($accounts, $this->allOn($accounts, $day), DateOnly::text($day));
        $groups = [];

        foreach (AccountKind::cases() as $kind) {
            $rows = $accounts
                ->filter(fn (Account $a): bool => $a->kind === $kind && isset($balances[$a->id]))
                ->map(fn (Account $a): array => ['account' => $a, 'balance' => $balances[$a->id]] + ($parts[$a->id] ?? []))
                ->values()
                ->all();

            if ($rows !== []) {
                $groups[] = new BalanceGroup($kind->plural(), $rows, Money::sum(array_column($rows, 'balance')));
            }
        }

        return $groups;
    }

    /**
     * The investment accounts' balances with their holdings (Keep 0.5, step
     * 12): each one's cash plus its holdings' value on the day, and the two
     * parts apart for the pages that show them. Other accounts are unchanged.
     *
     * @param  Collection<int, Account>  $accounts
     * @param  array<int, Money>  $cash  allOn()'s balances
     * @return array{0: array<int, Money>, 1: array<int, array{cash: Money, holdings: Money}>}
     */
    private function withHoldings(Collection $accounts, array $cash, string $day): array
    {
        if (! $accounts->contains(fn (Account $a): bool => $a->kind->isInvestment())) {
            return [$cash, []];
        }

        $values = app(HoldingsValue::class)->byAccount($day);
        $parts = [];

        foreach ($accounts as $account) {
            if (! $account->kind->isInvestment() || ! isset($cash[$account->id])) {
                continue;
            }

            $holdings = $values[$account->id] ?? Money::zero();
            $parts[$account->id] = ['cash' => $cash[$account->id], 'holdings' => $holdings];
            $cash[$account->id] = $cash[$account->id]->plus($holdings);
        }

        return [$cash, $parts];
    }

    /**
     * How many transactions need a category: those with none that are not
     * transfers or split, and split ones with a line that has none, in every
     * account, archived ones too: they count in the totals (Keep 0.3, W3).
     */
    public function needCategory(?Whose $whose = null): int
    {
        return ($whose ?? Whose::everyone())->rows(Transaction::query())
            ->needingCategory()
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
     * refunds lowering their own category, split lines each in their own
     * category (the one summing function, App\Balances\Lines). Limited to one
     * account when one is given; otherwise every account, archived ones too
     * (Keep 0.3, plan decision W3), or one Whose choice's (Keep 0.7).
     */
    public function spendingMonth(int $year, int $month, ?Account $account = null, ?Whose $whose = null): SpendingMonth
    {
        [$first, $last] = self::month($year, $month);
        $sums = app(Lines::class)->sums($first, $last, $account?->id, $whose);

        $categories = Category::query()->with('group')->whereIn('id', array_keys($sums->byCategory))->get()->keyBy('id');
        $out = [];
        $in = [];

        foreach ($sums->byCategory as $categoryId => $net) {
            $category = $categories[$categoryId];

            if ($category->kind === CategoryKind::Out) {
                $out[] = new CategoryTotal($category, $net->negated());
            } else {
                $in[] = new CategoryTotal($category, $net);
            }
        }

        if (! $sums->uncategorizedOut->isZero()) {
            $out[] = new CategoryTotal(null, $sums->uncategorizedOut);
        }

        if (! $sums->uncategorizedIn->isZero()) {
            $in[] = new CategoryTotal(null, $sums->uncategorizedIn);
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
     * The balance after each of some of an account's transactions (a page
     * of its list, newest first), as running() gives it, without loading the
     * account's whole history (Keep 0.3, plan decision W5): one sum of what
     * is newer than the page, then the amounts between its first and last
     * row.
     *
     * @param  iterable<Transaction>  $page  newest first, as the list orders them (date, then id)
     * @return list<array{transaction: Transaction, balance: Money}>
     */
    public function runningFor(Account $account, iterable $page): array
    {
        $rows = array_values(is_array($page) ? $page : iterator_to_array($page, false));

        if ($rows === []) {
            return [];
        }

        $newest = $rows[0];
        $oldest = $rows[count($rows) - 1];
        $newestDay = $newest->date->format('Y-m-d');

        $newer = Transaction::query()
            ->where('account_id', $account->id)
            ->where(fn ($q) => $q->where('date', '>', $newestDay)->orWhere(fn ($same) => $same->where('date', $newestDay)->where('id', '>', $newest->id)))
            ->sum('amount_minor');

        $balance = $this->current($account)->minus(self::cents($newer));
        $span = Transaction::query()->toBase()
            ->where('account_id', $account->id)
            ->whereBetween('date', [$oldest->date->format('Y-m-d'), $newestDay])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get(['id', 'amount_minor']);

        $after = [];
        $started = false;

        foreach ($span as $row) {
            $id = (int) $row->id;

            // Same-day rows added after the page's first are already in "newer".
            if (! $started && $id !== $newest->id) {
                continue;
            }

            $started = true;
            $after[$id] = $balance;
            $balance = $balance->minus(Money::ofMinor((int) $row->amount_minor));

            if ($id === $oldest->id) {
                break;
            }
        }

        return array_map(static fn (Transaction $t): array => ['transaction' => $t, 'balance' => $after[$t->id]], $rows);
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
