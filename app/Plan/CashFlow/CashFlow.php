<?php

namespace App\Plan\CashFlow;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\Categories\CategoryKind;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\PlannedItem;
use App\Models\RecurringItem;
use App\Models\RecurringOccurrence;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\Debt\Interest;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\Minimum;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Terms;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Month;
use App\Support\Saving;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cash flow (Keep 0.4, plan section C, decisions X5 to X9): will each
 * account you pay from stay above the line you set over the next 30, 60 or
 * 90 days? Worked out from the tables each time, never stored.
 *
 * - Which accounts: checking and cash by default; savings, cards, loans and
 *   others only when switched on; never an archived one.
 * - What goes in, from the balance at the end of today: confirmed, active
 *   recurring items on their expected dates from tomorrow (not after an
 *   item's end, not a skipped date); a transfer item between two included
 *   accounts moves money from one to the other, so it nets to zero added up;
 *   one to an account not included is money out. An expected date before
 *   today (or today) with no payment, from the last 45 days, is assumed
 *   tomorrow; older ones are listed, not counted. One-time expected items on
 *   their dates until they are done. Everyday spending, when on: the money
 *   out of the last 90 days ending yesterday that is not a transfer, a
 *   recurring item's payment or a one-time item's payment (gross), spread
 *   evenly, through day d = total x d / 90, half up.
 * - The low point is the first lowest end-of-day balance; the warning is the
 *   first day below the account's cushion (default $0.00), for accounts with
 *   the warning on (every kind but cash, unless switched on), caused by that
 *   day's largest money-out event, or by everyday spending when none.
 */
final class CashFlow
{
    public const HORIZONS = [30, 60, 90];

    public const OVERDUE_DAYS = 45;

    public const EVERYDAY_DAYS = 90;

    public const DAYS_SETTING = 'cash_flow_days';

    public const EVERYDAY_SETTING = 'cash_flow_everyday';

    public function __construct(
        private readonly Balances $balances,
        private readonly RecurringService $recurring,
        private readonly HouseholdSettings $settings,
    ) {}

    /** Whether an account is in cash flow: its own switch, or by its kind (checking and cash). Never when archived. */
    public static function includes(Account $account): bool
    {
        if ($account->isArchived()) {
            return false;
        }

        return $account->in_cash_flow ?? in_array($account->kind, [AccountKind::Checking, AccountKind::Cash], true);
    }

    /** Whether the low-balance warning is on for an account: its own switch, or by its kind (all but cash). */
    public static function warns(Account $account): bool
    {
        return $account->low_balance_warning ?? $account->kind !== AccountKind::Cash;
    }

    /** @return Collection<int, Account> the accounts in cash flow, in Home's order */
    public function accounts(): Collection
    {
        return Account::query()->active()->orderBy('id')->get()->filter(fn (Account $a): bool => self::includes($a))->values();
    }

    /** The horizon set as the default: 30 unless 60 or 90 is saved. */
    public function defaultHorizon(): int
    {
        $days = (int) $this->settings->get(self::DAYS_SETTING);

        return in_array($days, self::HORIZONS, true) ? $days : 30;
    }

    /** Everyday spending is on unless switched off. */
    public function defaultEveryday(): bool
    {
        return $this->settings->get(self::EVERYDAY_SETTING) !== '0';
    }

    public function project(string $today, int $horizon = 30, bool $everyday = true): Projection
    {
        if (! in_array($horizon, self::HORIZONS, true)) {
            $horizon = 30;
        }

        $accounts = $this->accounts();
        $included = array_flip($accounts->modelKeys());
        $tomorrow = DateOnly::parse($today)->addDay()->format('Y-m-d');
        $last = DateOnly::parse($today)->addDays($horizon)->format('Y-m-d');
        $events = [];
        $listed = [];

        foreach ($accounts as $account) {
            $events[$account->id] = [];
            $listed[$account->id] = [];
        }

        $skipped = $this->recurring->skippedDates();

        foreach ($this->recurring->active() as $item) {
            $from = isset($included[$item->account_id]);
            $to = $item->isTransfer() && isset($included[$item->transfer_account_id]);

            if (! $from && ! $to) {
                continue;
            }

            $paid = RecurringOccurrence::query()->where('recurring_item_id', $item->id)->whereNotNull('transaction_id')->pluck('due_date')->map(fn ($d) => DateOnly::text($d))->flip();
            $add = function (Event $event) use (&$events, $item, $from, $to): void {
                if ($from) {
                    $events[$item->account_id][] = $event;
                }

                // A transfer into another included account: the money arrives there.
                if ($to) {
                    $events[$item->transfer_account_id][] = new Event($event->date, $event->name, $event->amount->negated(), $event->kind, $event->since, $event->about, $item);
                }
            };

            // Overdue: an expected date up to today with nothing paying it, not skipped.
            if ($item->next_date !== null && $item->next_date->format('Y-m-d') <= $today) {
                foreach ($this->recurring->schedule($item, $item->next_date, $today) as $date) {
                    $day = $date->format('Y-m-d');

                    if (isset($paid[$day]) || isset($skipped[$item->id][$day])) {
                        continue;
                    }

                    if ((int) DateOnly::parse($day)->diffInDays(DateOnly::parse($today)) <= self::OVERDUE_DAYS) {
                        $add(new Event($tomorrow, $item->name, $item->amount(), Event::OVERDUE, $day, $item->about, $item));
                    } elseif ($from) {
                        $listed[$item->account_id][] = ['item' => $item, 'since' => $day];
                    }
                }
            }

            $start = $item->next_date !== null && $item->next_date->format('Y-m-d') > $tomorrow ? $item->next_date->format('Y-m-d') : $tomorrow;

            foreach ($this->recurring->schedule($item, $start, $last) as $date) {
                $day = $date->format('Y-m-d');

                if (isset($paid[$day]) || isset($skipped[$item->id][$day])) {
                    continue;
                }

                $kind = $item->isTransfer() ? Event::TRANSFER : match ($item->kind) {
                    RecurringItem::INCOME => Event::INCOME,
                    RecurringItem::SUBSCRIPTION => Event::SUBSCRIPTION,
                    default => Event::BILL,
                };
                $add(new Event($day, $item->name, $item->amount(), $kind, null, $item->about, $item));
            }
        }

        foreach (PlannedItem::query()->whereNull('transaction_id')->where('date', '>', $today)->where('date', '<=', $last)->orderBy('date')->orderBy('id')->get() as $planned) {
            $amount = $planned->amount();

            if (isset($included[$planned->account_id])) {
                $events[$planned->account_id][] = new Event($planned->date->format('Y-m-d'), $planned->name, $amount, Event::ONE_TIME, planned: $planned);
            }

            if ($planned->transfer_account_id !== null && isset($included[$planned->transfer_account_id])) {
                $events[$planned->transfer_account_id][] = new Event($planned->date->format('Y-m-d'), $planned->name, $amount->negated(), Event::ONE_TIME, planned: $planned);
            }
        }

        $projections = [];

        foreach ($accounts as $account) {
            $list = $events[$account->id];
            usort($list, static fn (Event $a, Event $b): int => strcmp($a->date, $b->date));
            $projections[] = $this->accountProjection($account, $today, $horizon, $list, $everyday ? $this->everyday($account, $today) : null, $listed[$account->id]);
        }

        $all = [];
        $allLow = null;

        for ($d = 0; $d < $horizon && $projections !== []; $d++) {
            $sum = Money::sum(array_map(static fn (AccountProjection $p): Money => $p->days[$d]['end'], $projections));
            $all[] = ['date' => $projections[0]->days[$d]['date'], 'end' => $sum];

            if ($allLow === null || $sum->compareTo($allLow['balance']) < 0) {
                $allLow = ['date' => $projections[0]->days[$d]['date'], 'balance' => $sum];
            }
        }

        return new Projection($today, $horizon, $tomorrow, $last, $everyday, $projections, Money::sum(array_map(static fn (AccountProjection $p): Money => $p->start, $projections)), $all, $allLow);
    }

    /**
     * @param  list<Event>  $events  sorted by date
     * @param  list<array{item: RecurringItem, since: string}>  $listed
     */
    private function accountProjection(Account $account, string $today, int $horizon, array $events, ?Everyday $everyday, array $listed): AccountProjection
    {
        $start = $this->balances->on($account, $today) ?? Money::zero();
        $cushion = Money::ofMinor($account->cushion_minor ?? 0);
        $warns = self::warns($account);
        $byDate = [];

        foreach ($events as $event) {
            $byDate[$event->date][] = $event;
        }

        $balance = $start;
        $previous = Money::zero();
        $days = [];
        $low = null;
        $warning = null;

        for ($d = 1; $d <= $horizon; $d++) {
            $date = DateOnly::parse($today)->addDays($d)->format('Y-m-d');
            $todays = $byDate[$date] ?? [];
            $spend = Money::zero();

            if ($everyday !== null) {
                $through = $everyday->through($d);
                $spend = $through->minus($previous);
                $previous = $through;
            }

            $balance = $balance->plus(Money::sum(array_map(static fn (Event $e): Money => $e->amount, $todays)))->plus($spend);
            $days[] = ['day' => $d, 'date' => $date, 'events' => $todays, 'everyday' => $spend, 'end' => $balance];

            if ($low === null || $balance->compareTo($low['balance']) < 0) {
                $low = ['date' => $date, 'balance' => $balance];
            }

            if ($warning === null && $warns && $balance->compareTo($cushion) < 0) {
                $outs = array_values(array_filter($todays, static fn (Event $e): bool => $e->amount->isNegative()));
                usort($outs, static fn (Event $a, Event $b): int => $a->amount->compareTo($b->amount));
                $warning = ['date' => $date, 'balance' => $balance, 'cushion' => $cushion, 'cause' => $outs === [] ? null : $outs[0]->name, 'below' => $cushion->minus($balance)];
            }
        }

        return new AccountProjection($account, $start, $cushion, $warns, $everyday, $days, $low ?? ['date' => $today, 'balance' => $start], $warning, $listed, Money::sum(array_map(static fn (Event $e): Money => $e->amount, $events)));
    }

    /**
     * An account's everyday spending: money out over the last 90 days ending
     * yesterday (from its opening date, when later), not a transfer, not a
     * recurring item's payment, not a one-time item's payment; gross.
     */
    public function everyday(Account $account, string $today): Everyday
    {
        $end = DateOnly::parse($today)->subDay();
        $start = $end->subDays(self::EVERYDAY_DAYS - 1);
        $opening = $account->opening_date;

        if ($opening->greaterThan($start)) {
            $start = $opening;
        }

        $days = $start->greaterThan($end) ? 0 : (int) $start->diffInDays($end) + 1;
        $total = 0;
        $count = 0;
        $excluded = 0;
        $refunds = 0;

        if ($days > 0) {
            $linked = RecurringOccurrence::query()->whereNotNull('transaction_id')->pluck('transaction_id')->flip();
            $done = PlannedItem::query()->whereNotNull('transaction_id')->pluck('transaction_id')->flip();
            $keys = $this->payeeKeys($account);
            $income = Category::query()->where('kind', CategoryKind::In->value)->pluck('id')->flip();

            $rows = Transaction::query()->toBase()->where('account_id', $account->id)->whereNull('transfer_peer_id')->whereNull('investment_activity_id')
                ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])->orderBy('date')->orderBy('id')
                ->get(['id', 'amount_minor', 'payee', 'bank_text', 'category_id']);

            foreach ($rows as $row) {
                $amount = (int) $row->amount_minor;

                if ($amount >= 0) {
                    if ($row->category_id === null || ! isset($income[(int) $row->category_id])) {
                        $refunds += $amount;
                    }

                    continue;
                }

                if (isset($done[(int) $row->id])) {
                    continue;
                }

                if (isset($linked[(int) $row->id]) || self::matchesAny($keys, (string) $row->payee, $row->bank_text === null ? null : (string) $row->bank_text)) {
                    $excluded += $amount;

                    continue;
                }

                $total += $amount;
                $count++;
            }
        }

        return new Everyday($start->format('Y-m-d'), $end->format('Y-m-d'), $days, Money::ofMinor($total), $count, Money::ofMinor($excluded), Money::ofMinor($refunds));
    }

    /**
     * The first two words of the payee of each recurring item (not a transfer)
     * paid from or into the account, any status: a row whose payee or bank
     * text starts with one is that item's payment (approved November 18, the
     * stricter match), for rows never linked to it.
     *
     * @return list<string>
     */
    private function payeeKeys(Account $account): array
    {
        return RecurringItem::query()->where('account_id', $account->id)->whereNull('transfer_account_id')->pluck('payee')
            ->map(fn (string $payee): string => self::payeeKey($payee))->filter(fn (string $k): bool => $k !== '')->unique()->values()->all();
    }

    /** "VERIZON WIRELESS" from "Verizon Wireless Payments": the first two words, in capitals. */
    public static function payeeKey(string $payee): string
    {
        $words = preg_split('/\s+/u', trim(mb_strtoupper($payee)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_slice($words, 0, 2));
    }

    /** @param  list<string>  $keys */
    private static function matchesAny(array $keys, string $payee, ?string $bankText): bool
    {
        $payee = mb_strtoupper($payee);
        $bank = $bankText === null ? null : mb_strtoupper($bankText);

        foreach ($keys as $key) {
            if (str_starts_with($payee, $key) || ($bank !== null && str_starts_with($bank, $key))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cards (and loans) owed money today with no active payment item: their
     * balance isn't in the projection.
     *
     * @return list<array{account: Account, balance: Money}>
     */
    public function withoutPaymentItem(string $today, AccountKind $kind = AccountKind::Credit): array
    {
        $paid = RecurringItem::query()->where('status', RecurringItem::ACTIVE)->whereNotNull('transfer_account_id')->pluck('transfer_account_id')->flip();
        $out = [];

        foreach (Account::query()->active()->where('kind', $kind->value)->orderBy('id')->get() as $account) {
            $balance = $this->balances->on($account, $today);

            if ($balance !== null && $balance->isNegative() && ! isset($paid[$account->id])) {
                $out[] = ['account' => $account, 'balance' => $balance];
            }
        }

        return $out;
    }

    /**
     * What the projection leaves out that happened in the last 90 days:
     * transfers out of an included account to one not included with no item
     * behind them (a card paid by hand, the ATM).
     *
     * @return array{start: string, end: string, count: int, total: Money}
     */
    public function notInProjection(string $today): array
    {
        $end = DateOnly::parse($today)->subDay()->format('Y-m-d');
        $start = DateOnly::parse($today)->subDays(self::EVERYDAY_DAYS)->format('Y-m-d');
        $included = $this->accounts()->modelKeys();
        $linked = RecurringOccurrence::query()->whereNotNull('transaction_id')->pluck('transaction_id')->flip();
        $items = RecurringItem::query()->whereNotNull('transfer_account_id')->get(['account_id', 'transfer_account_id']);
        $count = 0;
        $total = Money::zero();

        foreach (Transaction::query()->with('peer')->whereIn('account_id', $included)->whereNotNull('transfer_peer_id')->where('amount_minor', '<', 0)->whereBetween('date', [$start, $end])->get() as $row) {
            $to = $row->peer?->account_id;

            if ($to === null || in_array($to, $included, true) || isset($linked[$row->id])) {
                continue;
            }

            if ($items->contains(fn ($i): bool => (int) $i->account_id === (int) $row->account_id && (int) $i->transfer_account_id === (int) $to)) {
                continue;
            }

            $count++;
            $total = $total->plus($row->amount());
        }

        return ['start' => $start, 'end' => $end, 'count' => $count, 'total' => $total];
    }

    /**
     * For "Add its payment" (a card or loan with no payment item): what it
     * owes today and, when its terms are typed, its due day and next month's
     * minimum worked out from them. For reference only: the amount is never
     * filled in for you.
     *
     * @return array{owed: Money, due_day: int|null, next_due: string|null, minimum: Money|null, month: string}
     */
    public function paymentReference(Account $account, string $today): array
    {
        $owed = ($this->balances->on($account, $today) ?? Money::zero())->negated();
        $row = DB::table('debt_terms')->where('account_id', $account->id)->first();
        $month = Month::next(Month::of($today));

        if ($row === null) {
            return ['owed' => $owed, 'due_day' => null, 'next_due' => null, 'minimum' => null, 'month' => $month];
        }

        $terms = new Terms(
            aprMilli: (int) $row->apr_milli,
            method: InterestMethod::from($row->interest_method),
            minimumRule: MinimumRule::from($row->minimum_rule),
            promoAprMilli: $row->promo_apr_milli === null ? null : (int) $row->promo_apr_milli,
            promoUntil: $row->promo_until === null ? null : substr((string) $row->promo_until, 0, 10),
            rateCanChange: (bool) $row->rate_can_change,
            minimumAmount: $row->minimum_minor === null ? null : Money::ofMinor((int) $row->minimum_minor),
            minimumPercentMilli: $row->minimum_percent_milli === null ? null : (int) $row->minimum_percent_milli,
            minimumFloor: $row->minimum_floor_minor === null ? null : Money::ofMinor((int) $row->minimum_floor_minor),
            dueDay: $row->due_day === null ? null : (int) $row->due_day,
        );
        $minimum = null;

        if ($owed->isPositive()) {
            $interest = Interest::forMonth($terms, $owed, $month)->amount;
            $minimum = Minimum::forMonth($terms, $owed->plus($interest), $interest);
        }

        $next = null;

        if ($terms->dueDay !== null) {
            $thisMonth = Month::of($today);
            $candidate = Month::first($thisMonth)->setDay(min($terms->dueDay, Month::last($thisMonth)->day));

            if ($candidate->format('Y-m-d') <= $today) {
                $candidate = Month::first($month)->setDay(min($terms->dueDay, Month::last($month)->day));
            }

            $next = $candidate->format('Y-m-d');
        }

        return ['owed' => $owed, 'due_day' => $terms->dueDay, 'next_due' => $next, 'minimum' => $minimum, 'month' => $month];
    }

    /** An account's switch, cushion and warning, on the cash-flow page or its own form. */
    public function saveAccount(Account $account, ?bool $included, Money $cushion, ?bool $warn): void
    {
        if ($cushion->isNegative()) {
            throw new KeepException('Enter a cushion of zero or more. Zero means the warning is about going below zero.');
        }

        Saving::run(function () use ($account, $included, $cushion, $warn): void {
            $account->refresh();

            $before = ['in_cash_flow' => $account->in_cash_flow, 'cushion' => Money::ofMinor($account->cushion_minor ?? 0)->toPlainString(), 'low_balance_warning' => $account->low_balance_warning];

            // A switch that says what the kind would anyway is stored as "by kind".
            $byKind = in_array($account->kind, [AccountKind::Checking, AccountKind::Cash], true);
            $account->in_cash_flow = $included === null || $included === $byKind ? null : $included;
            $account->cushion_minor = $cushion->minor();
            $warnsByKind = $account->kind !== AccountKind::Cash;
            $account->low_balance_warning = $warn === null || $warn === $warnsByKind ? null : $warn;
            $after = ['in_cash_flow' => $account->in_cash_flow, 'cushion' => $cushion->toPlainString(), 'low_balance_warning' => $account->low_balance_warning];

            if ($after !== $before) {
                $account->save();
                History::record(Action::CASH_FLOW_ACCOUNT, 'account', $account->id, $before, $after);
            }
        });
    }
}
