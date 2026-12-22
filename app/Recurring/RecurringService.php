<?php

namespace App\Recurring;

use Anvil\Core\Clock;
use App\Budget\BudgetService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringDismissal;
use App\Models\RecurringItem;
use App\Models\RecurringOccurrence;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Month;
use App\Support\Saving;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Recurring bills, subscriptions and income (Keep 0.2, plan decisions V8 to
 * V10; mockup questions VM5 to VM10).
 *
 * - Proposals come from App\Recurring\Detector; you confirm or dismiss each
 *   one, and a dismissal is remembered. You can add one by hand too,
 *   including a regular transfer (a card's autopay, a loan payment), which
 *   is shown as a transfer and never counted as spending (VM5).
 * - An item's expected dates run from its next date by its rhythm, both
 *   ways. A monthly, three-monthly or yearly item keeps its day of the month
 *   (Keep 0.3): a short month uses its last day, and the month after goes
 *   back to the item's day. A transaction that matches an expected date (its payee, or for a
 *   transfer item a transfer to its other account; within 5 days; within 20%
 *   of the amount, 50% when it is "about") marks that occurrence paid, and the
 *   next date moves on. A date that has passed with nothing seen is "Not seen
 *   yet".
 * - Subscriptions: each active one's cost a year is exact (the amount times
 *   52, 26, 24, 12, 4 or 1); a month is the year over 12, rounded half up.
 * - Keep 0.4 (plan decision X9): an item can end on a day (no expected date
 *   after it), and one expected date can be skipped ("Skip this one"): it is
 *   not expected, not "not seen yet" and not counted in cash flow; a payment
 *   that comes anyway still pays it. A skipped date that has passed no longer
 *   holds the next date back.
 */
final class RecurringService
{
    /** How many days off an expected date a payment may be. */
    public const WINDOW = 5;

    public function __construct(private readonly Detector $detector) {}

    // ---------------------------------------------------------------------
    // Proposals

    /**
     * Detection's proposals that are not confirmed (an item with the same
     * payee, the same way, exists) or dismissed.
     *
     * @param  array{proposals: list<Proposal>}|null  $analysis  detection's verdict when the caller has it already
     * @return list<Proposal>
     */
    public function proposals(DateTimeInterface|string $today, ?array $analysis = null): array
    {
        $known = [];

        foreach (RecurringItem::query()->get(['payee', 'amount_minor']) as $item) {
            $known[$item->payee.'|'.($item->amount_minor < 0 ? 'out' : 'in')] = true;
        }

        foreach (RecurringDismissal::query()->get(['payee', 'direction']) as $dismissal) {
            $known[$dismissal->payee.'|'.$dismissal->direction] = true;
        }

        return array_values(array_filter(($analysis ?? $this->detector->analyze($today))['proposals'], static fn (Proposal $p): bool => ! isset($known[$p->key()])));
    }

    /** The proposal for one payee and direction, if detection still makes it. */
    public function proposal(string $payee, string $direction, DateTimeInterface|string $today): ?Proposal
    {
        foreach ($this->proposals($today) as $proposal) {
            if ($proposal->payee === $payee && $proposal->direction === $direction) {
                return $proposal;
            }
        }

        return null;
    }

    /**
     * Confirm a proposal as it is, or with your own name, kind, category and account.
     *
     * @param  array{name?: string, kind?: string, category_id?: int|null}  $changes
     */
    public function confirm(Proposal $proposal, array $changes = []): RecurringItem
    {
        return $this->create([
            'name' => $changes['name'] ?? $proposal->payee,
            'kind' => $changes['kind'] ?? $proposal->kind,
            'payee' => $proposal->payee,
            'account_id' => $proposal->accountId,
            'category_id' => array_key_exists('category_id', $changes) ? $changes['category_id'] : $proposal->category?->id,
            'transfer_account_id' => null,
            'rhythm' => $proposal->rhythm,
            'month_days' => $proposal->monthDays,
            'amount' => $proposal->amount,
            'about' => $proposal->about,
            'next_date' => $proposal->next->format('Y-m-d'),
            'anchor_day' => $proposal->anchorDay,
        ], RecurringItem::CONFIRMED);
    }

    /** Dismiss a proposal: the same payee, the same way, is not offered again. */
    public function dismiss(string $payee, string $direction, ?Rhythm $rhythm = null): void
    {
        Saving::run(function () use ($payee, $direction, $rhythm): void {
            $dismissal = RecurringDismissal::query()->firstOrNew(['payee' => $payee, 'direction' => $direction]);
            $dismissal->rhythm = $rhythm?->value;
            $dismissal->dismissed_at = Clock::utc();
            $dismissal->user_id = auth()->id();
            $dismissal->save();

            History::record(Action::RECURRING_DISMISSED, 'recurring_item', null, null, ['payee' => $payee, 'direction' => $direction, 'rhythm' => $rhythm?->value]);
        });
    }

    // ---------------------------------------------------------------------
    // Items

    /**
     * Add an item by hand (a bill not seen yet, a yearly one seen once, a
     * regular transfer).
     *
     * @param  array{name: string, kind: string, payee?: string|null, account_id: int, category_id?: int|null, transfer_account_id?: int|null, rhythm: Rhythm, month_days?: string|null, amount: Money, about?: bool, next_date: string, review?: bool}  $values
     */
    public function add(array $values): RecurringItem
    {
        return $this->create($values, RecurringItem::BY_HAND);
    }

    /** @param  array<string, mixed>  $values  as add() */
    public function update(RecurringItem $item, array $values): RecurringItem
    {
        return Saving::run(function () use ($item, $values): RecurringItem {
            $item->refresh();

            $before = $item->snapshot();
            $this->fill($item, $values + ['rhythm' => $item->rhythm, 'amount' => $item->amount(), 'account_id' => $item->account_id, 'name' => $item->name, 'kind' => $item->kind, 'next_date' => $item->next_date?->format('Y-m-d'), 'ends_on' => $item->ends_on?->format('Y-m-d')]);
            $item->save();
            $after = $item->snapshot();
            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::RECURRING_EDITED, 'recurring_item', $item->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }

            // The payments are found again; the skipped dates stay skipped (Keep 0.4).
            RecurringOccurrence::query()->where('recurring_item_id', $item->id)->whereNull('skipped_at')->delete();
            RecurringOccurrence::query()->where('recurring_item_id', $item->id)->whereNotNull('skipped_at')->update(['transaction_id' => null]);
            $this->refresh($item, DateOnly::today());

            return $item;
        });
    }

    public function cancel(RecurringItem $item, DateTimeInterface|string $on): RecurringItem
    {
        return Saving::run(function () use ($item, $on): RecurringItem {
            $item->refresh();

            if (! $item->isActive()) {
                return $item;
            }

            $item->status = RecurringItem::CANCELLED;
            $item->cancelled_on = DateOnly::text($on);
            $item->next_date = null;
            $item->save();
            History::record(Action::RECURRING_CANCELLED, 'recurring_item', $item->id, ['status' => RecurringItem::ACTIVE], ['status' => RecurringItem::CANCELLED, 'cancelled_on' => $item->cancelled_on->format('Y-m-d')]);

            return $item;
        });
    }

    public function setReview(RecurringItem $item, bool $review): RecurringItem
    {
        return Saving::run(function () use ($item, $review): RecurringItem {
            $item->refresh();

            if ($item->review !== $review) {
                $item->review = $review;
                $item->save();
                History::record(Action::RECURRING_EDITED, 'recurring_item', $item->id, ['review' => ! $review], ['review' => $review]);
            }

            return $item;
        });
    }

    public function delete(RecurringItem $item): void
    {
        Saving::run(function () use ($item): void {
            $item->refresh();

            $before = $item->snapshot();
            $id = $item->id;
            $item->delete();
            History::record(Action::RECURRING_DELETED, 'recurring_item', $id, $before, null);
        });
    }

    /**
     * Skip one expected date ("Skip this one", Keep 0.4, X9): it is no longer
     * expected or counted in cash flow. A date already paid can't be skipped.
     */
    public function skip(RecurringItem $item, DateTimeInterface|string $date): void
    {
        $day = DateOnly::text($date);

        Saving::run(function () use ($item, $day): void {
            $item->refresh();

            if (! $item->isActive() || ! $this->isExpectedOn($item, $day)) {
                throw new KeepException("{$item->name} isn't expected on ".DateOnly::parse($day)->format('M j, Y').'.');
            }

            $occurrence = RecurringOccurrence::query()->firstOrNew(['recurring_item_id' => $item->id, 'due_date' => $day]);

            if ($occurrence->transaction_id !== null) {
                throw new KeepException("{$item->name} on ".DateOnly::parse($day)->format('M j').' is already paid.');
            }

            if ($occurrence->skipped_at !== null) {
                return;
            }

            $occurrence->skipped_at = Clock::utc();
            $occurrence->save();
            History::record(Action::RECURRING_SKIPPED, 'recurring_item', $item->id, null, ['skipped' => $day]);
            $this->refresh($item, DateOnly::today());
        });
    }

    /** Undo a skip: the date is expected again. */
    public function unskip(RecurringItem $item, DateTimeInterface|string $date): void
    {
        $day = DateOnly::text($date);

        Saving::run(function () use ($item, $day): void {
            $item->refresh();

            $occurrence = RecurringOccurrence::query()->where('recurring_item_id', $item->id)->where('due_date', $day)->whereNotNull('skipped_at')->first();

            if ($occurrence === null) {
                return;
            }

            $paid = $occurrence->transaction_id !== null;

            if ($paid) {
                $occurrence->skipped_at = null;
                $occurrence->save();
            } else {
                $occurrence->delete();
            }

            History::record(Action::RECURRING_UNSKIPPED, 'recurring_item', $item->id, ['skipped' => $day], null);

            // A skipped date that had passed is expected again: the next date moves back to it.
            if (! $paid && $item->isActive() && $item->next_date !== null && $day < $item->next_date->format('Y-m-d')) {
                $item->next_date = $day;
                $item->save();
            }

            $this->refresh($item, DateOnly::today());
        });
    }

    /**
     * Mark an expected date paid by a transaction you chose ("It was paid",
     * Keep 0.4, X7): in the item's account, the same way, not already paying
     * another date.
     */
    public function markPaid(RecurringItem $item, DateTimeInterface|string $date, Transaction $transaction): void
    {
        $day = DateOnly::text($date);

        Saving::run(function () use ($item, $day, $transaction): void {
            $item->refresh();
            $transaction->refresh();

            if (! $this->isExpectedOn($item, $day)) {
                throw new KeepException("{$item->name} isn't expected on ".DateOnly::parse($day)->format('M j, Y').'.');
            }

            if (! $this->stillPays($item, $transaction)) {
                throw new KeepException("That transaction can't pay {$item->name}: choose one from {$item->account->name}, the same way.");
            }

            if (RecurringOccurrence::query()->where('transaction_id', $transaction->id)->where(fn ($q) => $q->where('recurring_item_id', '!=', $item->id)->orWhere('due_date', '!=', $day))->exists()) {
                throw new KeepException('That transaction already pays another expected date.');
            }

            RecurringOccurrence::query()->updateOrCreate(['recurring_item_id' => $item->id, 'due_date' => $day], ['transaction_id' => $transaction->id, 'skipped_at' => null]);
            History::record(Action::RECURRING_PAID, 'recurring_item', $item->id, null, ['date' => $day, 'transaction_id' => $transaction->id]);
            $this->refresh($item, DateOnly::today());
        });
    }

    /** Whether one expected date of an item is skipped. */
    public function isSkipped(RecurringItem $item, DateTimeInterface|string $date): bool
    {
        return RecurringOccurrence::query()->where('recurring_item_id', $item->id)->where('due_date', DateOnly::text($date))->whereNotNull('skipped_at')->exists();
    }

    /**
     * Every skipped date, by item id, then "YYYY-MM-DD".
     *
     * @return array<int, array<string, true>>
     */
    public function skippedDates(): array
    {
        $dates = [];

        foreach (RecurringOccurrence::query()->whereNotNull('skipped_at')->get(['recurring_item_id', 'due_date']) as $o) {
            $dates[$o->recurring_item_id][$o->due_date->format('Y-m-d')] = true;
        }

        return $dates;
    }

    /**
     * The item's next date that is still expected: its next date, or the
     * first after it that isn't skipped; null when none is left (cancelled,
     * or past its end).
     */
    public function nextExpected(RecurringItem $item): ?CarbonImmutable
    {
        if (! $item->isActive() || $item->next_date === null) {
            return null;
        }

        $skipped = $this->skippedDates()[$item->id] ?? [];

        foreach ($this->schedule($item, $item->next_date, $item->next_date->addMonthsNoOverflow(25)) as $date) {
            if (! isset($skipped[$date->format('Y-m-d')])) {
                return $date;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Expected dates and payments

    /**
     * An item's expected dates from one day to another, both included.
     *
     * @return list<CarbonImmutable>
     */
    public function schedule(RecurringItem $item, DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        if ($item->next_date === null) {
            return [];
        }

        $from = DateOnly::text($from);
        $to = DateOnly::text($to);
        $dates = [];

        // Keep 0.4 (X9): nothing is expected after the item's end.
        if ($item->ends_on !== null && $item->ends_on->format('Y-m-d') < $to) {
            $to = $item->ends_on->format('Y-m-d');
        }

        if ($from > $to) {
            return [];
        }

        if ($item->rhythm === Rhythm::TwiceAMonth) {
            $days = array_map('intval', explode(',', (string) ($item->month_days ?: $item->next_date->format('j'))));

            foreach (Month::range(Month::of($from), Month::of($to)) as $month) {
                foreach ($days as $day) {
                    $date = Month::first($month)->setDay(min($day, Month::last($month)->day));
                    $text = $date->format('Y-m-d');

                    if ($text >= $from && $text <= $to) {
                        $dates[$text] = $date;
                    }
                }
            }

            ksort($dates);

            return array_values($dates);
        }

        // Back from the next date to the start of the range, then forward to its end.
        $k = 0;

        do {
            $k++;
            $date = $item->rhythm->step($item->next_date, -$k, $item->anchor_day);
        } while ($date->format('Y-m-d') >= $from);

        for ($k--; ; $k--) {
            $date = $k === 0 ? $item->next_date : $item->rhythm->step($item->next_date, -$k, $item->anchor_day);

            if ($date->format('Y-m-d') > $to) {
                break;
            }

            if ($date->format('Y-m-d') >= $from) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /**
     * The transaction that paid an expected date: in the item's account,
     * within 5 days, the same way, within 20% of the amount (50% when it is
     * "about"), and its payee (or, for a transfer item, a transfer to the
     * other account). The closest in date wins; one already used doesn't.
     *
     * @param  array<int, true>  $used  transaction ids already matched
     */
    public function match(RecurringItem $item, CarbonImmutable $date, array $used = []): ?Transaction
    {
        $tolerance = $item->about ? 50 : 20;
        $query = Transaction::query()
            ->where('account_id', $item->account_id)
            ->whereBetween('date', [$date->subDays(self::WINDOW)->format('Y-m-d'), $date->addDays(self::WINDOW)->format('Y-m-d')])
            ->where('amount_minor', $item->amount_minor < 0 ? '<' : '>', 0);

        if ($item->isTransfer()) {
            $query->whereHas('peer', fn ($q) => $q->where('account_id', $item->transfer_account_id));
        } else {
            $query->whereNull('transfer_peer_id')->whereNull('investment_activity_id');
        }

        $best = null;
        $cache = [];

        foreach ($query->orderBy('date')->orderBy('id')->get() as $transaction) {
            if (isset($used[$transaction->id])) {
                continue;
            }

            if (! $item->isTransfer() && Detector::keyOf($transaction, $cache) !== $item->payee) {
                continue;
            }

            if (abs(abs($transaction->amount_minor) - abs($item->amount_minor)) * 100 > abs($item->amount_minor) * $tolerance) {
                continue;
            }

            $distance = abs($transaction->date->diffInDays($date));

            if ($best === null || $distance < $best[0]) {
                $best = [$distance, $transaction];
            }
        }

        return $best[1] ?? null;
    }

    /**
     * Record which expected dates were paid (from some days back, a year and
     * more by default, to today), and move the next date on past the paid ones,
     * or back to one whose payment is gone.
     */
    public function refresh(RecurringItem $item, DateTimeInterface|string $today, int $days = 400): void
    {
        if (! $item->isActive() || $item->next_date === null) {
            return;
        }

        $today = DateOnly::parse($today);
        $used = RecurringOccurrence::query()->whereNotNull('transaction_id')->where('recurring_item_id', '!=', $item->id)->pluck('transaction_id')->flip()->map(fn () => true)->all();
        $from = $today->subDays($days);

        foreach ($this->schedule($item, $from, $today->addDays(self::WINDOW)) as $date) {
            $existing = RecurringOccurrence::query()->where('recurring_item_id', $item->id)->where('due_date', $date->format('Y-m-d'))->first();
            $stored = $existing?->transaction_id !== null ? Transaction::query()->find($existing->transaction_id) : null;

            if ($stored !== null && $this->stillPays($item, $stored)) {
                $used[$stored->id] = true;

                continue;
            }

            // A payment that no longer pays it (a transfer unlinked, or moved to
            // another account) is forgotten, so the date is expected again unless
            // another transaction pays it.
            if ($stored !== null) {
                $existing->transaction_id = null;
                $existing->save();
            }

            $paid = $this->match($item, $date, $used);

            if ($paid !== null) {
                $used[$paid->id] = true;
                RecurringOccurrence::query()->updateOrCreate(['recurring_item_id' => $item->id, 'due_date' => $date->format('Y-m-d')], ['transaction_id' => $paid->id]);
            }
        }

        // A payment that is gone (its transaction deleted, its import undone, or
        // it no longer pays the item) and not found again is expected again: the
        // next date moves back to it.
        $next = $item->next_date;
        $lost = RecurringOccurrence::query()->where('recurring_item_id', $item->id)->whereNull('transaction_id')->whereNull('skipped_at')
            ->where('due_date', '<', $next->format('Y-m-d'))->orderBy('due_date')->first();

        if ($lost !== null) {
            $next = $lost->due_date;
        }

        // The next date moves on past every expected date that was paid, and
        // past a skipped one once its day has gone (Keep 0.4).
        $guard = 0;
        $todayText = $today->format('Y-m-d');

        while ($guard++ < 60 && RecurringOccurrence::query()->where('recurring_item_id', $item->id)->where('due_date', $next->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNotNull('transaction_id')->orWhere(fn ($s) => $s->whereNotNull('skipped_at')->where('due_date', '<', $todayText)))->exists()) {
            $following = $this->schedule($item, $next->addDay(), $next->addMonthsNoOverflow(13));
            $next = $following[0] ?? $next;
        }

        if (! $next->equalTo($item->next_date)) {
            $item->next_date = $next->format('Y-m-d');
            $item->save();
        }
    }

    /**
     * Refresh every active item after an import (or its undo) or a change to a
     * transaction: the expected dates of the last 60 days, where a new payment
     * can land, and any payment that is gone.
     */
    public function refreshAll(DateTimeInterface|string $today, int $days = 60): void
    {
        foreach (RecurringItem::query()->where('status', RecurringItem::ACTIVE)->orderBy('id')->get() as $item) {
            $this->refresh($item, $today, $days);
        }
    }

    /**
     * The bill calendar for a stretch of days: each active item's expected
     * dates, with what paid them, or "not seen yet" once the date has passed,
     * or "due".
     *
     * @return list<array{date: CarbonImmutable, item: RecurringItem, status: string, paid: Transaction|null}>
     */
    public function calendar(DateTimeInterface|string $from, DateTimeInterface|string $to, DateTimeInterface|string $today): array
    {
        $today = DateOnly::text($today);
        $entries = [];
        $used = [];
        $skipped = $this->skippedDates();

        foreach ($this->active() as $item) {
            $stored = RecurringOccurrence::query()->with('transaction')->where('recurring_item_id', $item->id)->whereNotNull('transaction_id')->get()->keyBy(fn (RecurringOccurrence $o): string => $o->due_date->format('Y-m-d'));

            foreach ($this->schedule($item, $from, $to) as $date) {
                $paid = $stored[$date->format('Y-m-d')]->transaction ?? null;

                if ($paid !== null && ! $this->stillPays($item, $paid)) {
                    $paid = null;
                }

                if ($paid === null) {
                    $paid = $this->match($item, $date, $used);
                }

                if ($paid !== null) {
                    $used[$paid->id] = true;
                }

                $entries[] = [
                    'date' => $date,
                    'item' => $item,
                    'status' => $paid !== null ? 'paid' : (isset($skipped[$item->id][$date->format('Y-m-d')]) ? 'skipped' : ($date->format('Y-m-d') < $today ? 'not seen yet' : 'due')),
                    'paid' => $paid,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => [$a['date']->format('Y-m-d'), $a['item']->name] <=> [$b['date']->format('Y-m-d'), $b['item']->name]);

        return $entries;
    }

    /**
     * What is expected in the next days (from tomorrow): the items, the money
     * out (bills and subscriptions), the transfers out and the money in.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, items: list<array{date: CarbonImmutable, item: RecurringItem}>, out: Money, transfers: Money, in: Money}
     */
    public function coming(DateTimeInterface|string $today, int $days = 30): array
    {
        $from = DateOnly::parse($today)->addDay();
        $to = DateOnly::parse($today)->addDays($days);
        $items = [];
        $out = Money::zero();
        $transfers = Money::zero();
        $in = Money::zero();
        $skipped = $this->skippedDates();

        foreach ($this->active() as $item) {
            foreach ($this->schedule($item, $from, $to) as $date) {
                if (isset($skipped[$item->id][$date->format('Y-m-d')])) {
                    continue;
                }

                $items[] = ['date' => $date, 'item' => $item];

                if ($item->isTransfer()) {
                    $transfers = $transfers->plus($item->amount()->negated());
                } elseif ($item->amount_minor < 0) {
                    $out = $out->plus($item->amount()->negated());
                } else {
                    $in = $in->plus($item->amount());
                }
            }
        }

        usort($items, static fn (array $a, array $b): int => [$a['date']->format('Y-m-d'), $a['item']->name] <=> [$b['date']->format('Y-m-d'), $b['item']->name]);

        return ['from' => $from, 'to' => $to, 'items' => $items, 'out' => $out, 'transfers' => $transfers, 'in' => $in];
    }

    /**
     * Subscriptions (V9): each with its cost a month and a year, exact by its
     * rhythm, the price rise detection saw, your Review flag and whether it is
     * not seen yet; the yearly and monthly totals of the active ones.
     *
     * @return array{active: list<array{item: RecurringItem, annual: Money, monthly: Money, rise: array{from: Money, to: Money, date: CarbonImmutable}|null, not_seen_yet: bool}>, cancelled: list<RecurringItem>, yearly: Money, monthly: Money}
     */
    public function subscriptions(DateTimeInterface|string $today): array
    {
        $today = DateOnly::text($today);
        $rises = [];

        foreach ($this->detector->analyze($today)['proposals'] as $proposal) {
            if ($proposal->priceChange !== null && $proposal->isRise()) {
                $rises[$proposal->key()] = $proposal->priceChange;
            }
        }

        $active = [];
        $cancelled = [];
        $yearly = Money::zero();

        foreach (RecurringItem::query()->with(['account', 'category.group'])->where('kind', RecurringItem::SUBSCRIPTION)->orderBy('next_date')->orderBy('name')->get() as $item) {
            if (! $item->isActive()) {
                $cancelled[] = $item;

                continue;
            }

            $annual = Money::ofMinor(abs($item->amount_minor) * $item->rhythm->perYear());
            $yearly = $yearly->plus($annual);
            $active[] = [
                'item' => $item,
                'annual' => $annual,
                'monthly' => Money::ofMinor(BudgetService::halfUp($annual->minor(), 12)),
                'rise' => $rises[$item->payee.'|'.($item->amount_minor < 0 ? 'out' : 'in')] ?? null,
                'not_seen_yet' => $item->next_date !== null && $item->next_date->format('Y-m-d') < $today && ! $this->isSkipped($item, $item->next_date),
            ];
        }

        return ['active' => $active, 'cancelled' => $cancelled, 'yearly' => $yearly, 'monthly' => Money::ofMinor(BudgetService::halfUp($yearly->minor(), 12))];
    }

    /**
     * What is not seen yet: each active item whose next expected date has
     * passed with nothing paying it ("Riverside YMCA, due Oct 20").
     *
     * @return list<array{date: CarbonImmutable, item: RecurringItem, status: string, paid: null}>
     */
    public function notSeenYet(DateTimeInterface|string $today): array
    {
        $today = DateOnly::text($today);
        $skipped = $this->skippedDates();
        // An item that has ended keeps its last paid date as its next date (Keep 0.4): that one was seen.
        $paidNext = RecurringOccurrence::query()->whereNotNull('transaction_id')->join('recurring_items', 'recurring_items.id', '=', 'recurring_occurrences.recurring_item_id')
            ->whereColumn('recurring_occurrences.due_date', 'recurring_items.next_date')->pluck('recurring_occurrences.recurring_item_id')->flip();

        return $this->active()
            ->filter(fn (RecurringItem $item): bool => $item->next_date !== null && $item->next_date->format('Y-m-d') < $today && ! isset($paidNext[$item->id])
                && ! isset($skipped[$item->id][$item->next_date->format('Y-m-d')])
                && ($item->ends_on === null || $item->next_date->format('Y-m-d') <= $item->ends_on->format('Y-m-d')))
            ->sortBy(fn (RecurringItem $item): string => $item->next_date->format('Y-m-d').$item->name)
            ->map(fn (RecurringItem $item): array => ['date' => $item->next_date, 'item' => $item, 'status' => 'not seen yet', 'paid' => null])
            ->values()
            ->all();
    }

    /** @return Collection<int, RecurringItem> the active items */
    public function active(): Collection
    {
        return RecurringItem::query()->with(['account', 'category.group', 'transferAccount'])->where('status', RecurringItem::ACTIVE)->orderBy('name')->orderBy('id')->get();
    }

    // ---------------------------------------------------------------------

    /**
     * Whether a payment recorded for an expected date still pays it: in the
     * item's account, the same way, and for a transfer item still a transfer to
     * the other account (any other item's payment is no transfer). Its payee,
     * amount and date are not checked again, so a change by hand to those
     * leaves the date paid.
     */
    private function stillPays(RecurringItem $item, Transaction $transaction): bool
    {
        if ((int) $transaction->account_id !== (int) $item->account_id) {
            return false;
        }

        if ($item->amount_minor < 0 ? $transaction->amount_minor >= 0 : $transaction->amount_minor <= 0) {
            return false;
        }

        if ($item->isTransfer()) {
            return $transaction->transfer_peer_id !== null && (int) $transaction->peer?->account_id === (int) $item->transfer_account_id;
        }

        return $transaction->transfer_peer_id === null;
    }

    /** Whether a day is one of the item's expected dates. */
    private function isExpectedOn(RecurringItem $item, string $day): bool
    {
        foreach ($this->schedule($item, $day, $day) as $date) {
            if ($date->format('Y-m-d') === $day) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $values */
    private function create(array $values, string $added): RecurringItem
    {
        return Saving::run(function () use ($values, $added): RecurringItem {
            $item = new RecurringItem(['added' => $added, 'status' => RecurringItem::ACTIVE, 'review' => (bool) ($values['review'] ?? false)]);
            $this->fill($item, $values);
            $item->save();

            History::record($added === RecurringItem::CONFIRMED ? Action::RECURRING_CONFIRMED : Action::RECURRING_ADDED, 'recurring_item', $item->id, null, $item->snapshot());
            $this->refresh($item, DateOnly::today());

            return $item->refresh();
        });
    }

    /** @param  array<string, mixed>  $values */
    private function fill(RecurringItem $item, array $values): void
    {
        $name = trim((string) ($values['name'] ?? ''));

        if ($name === '') {
            throw new KeepException('Enter a name for it, such as Netflix or Rent.');
        }

        $kind = (string) ($values['kind'] ?? RecurringItem::BILL);

        if (! in_array($kind, [RecurringItem::BILL, RecurringItem::SUBSCRIPTION, RecurringItem::INCOME], true)) {
            throw new KeepException('Choose a bill, a subscription or income.');
        }

        $account = Account::query()->find($values['account_id'] ?? null) ?? throw new KeepException('Choose the account it is paid from or into.');
        $transferId = $values['transfer_account_id'] ?? null;
        $categoryId = $values['category_id'] ?? null;
        $amount = $values['amount'] instanceof Money ? $values['amount'] : throw new KeepException('Enter the amount.');

        if ($amount->isZero()) {
            throw new KeepException('Enter the amount, more than zero.');
        }

        if ($transferId !== null) {
            if ((int) $transferId === $account->id) {
                throw new KeepException('A transfer goes to another account.');
            }

            Account::query()->findOrFail($transferId);
            $categoryId = null;
            $amount = $amount->abs()->negated();
        } elseif ($kind === RecurringItem::INCOME) {
            $amount = $amount->abs();
        } elseif (! ($values['signed'] ?? false)) {
            $amount = $amount->abs()->negated();
        }

        if ($categoryId !== null && Category::query()->find($categoryId) === null) {
            throw new KeepException('That category no longer exists. Choose another.');
        }

        $rhythm = $values['rhythm'] instanceof Rhythm ? $values['rhythm'] : Rhythm::tryFrom((string) $values['rhythm']) ?? throw new KeepException('Choose how often it repeats.');
        $next = $values['next_date'] ?? null;

        if ($next === null || $next === '') {
            throw new KeepException('Choose the next date it is expected.');
        }

        $payee = trim((string) ($values['payee'] ?? ''));
        $nextText = DateOnly::text($next);

        // The day of the month it falls on (Keep 0.3): as given, or kept while the
        // next date is the one it already had, or else the next date's day.
        $anchor = $values['anchor_day'] ?? null;

        if ($rhythm->months() === null) {
            $anchor = null;
        } elseif ($anchor === null) {
            $anchor = $item->exists && $item->anchor_day !== null && $item->next_date?->format('Y-m-d') === $nextText && $item->rhythm === $rhythm
                ? $item->anchor_day
                : (int) DateOnly::parse($nextText)->format('j');
        }

        // Keep 0.4 (X9): the day it ends, optional, not before its next date.
        if (array_key_exists('ends_on', $values)) {
            $ends = $values['ends_on'] === null || $values['ends_on'] === '' ? null : DateOnly::text($values['ends_on']);

            if ($ends !== null && $ends < $nextText) {
                throw new KeepException('Choose an end on or after the next date, '.DateOnly::parse($nextText)->format('M j, Y').'.');
            }

            $item->ends_on = $ends;
        }

        $item->fill([
            'name' => mb_substr($name, 0, 100),
            'kind' => $kind,
            'payee' => mb_substr($payee !== '' ? $payee : $name, 0, 255),
            'account_id' => $account->id,
            'category_id' => $categoryId,
            'transfer_account_id' => $transferId,
            'rhythm' => $rhythm,
            'month_days' => $rhythm === Rhythm::TwiceAMonth ? ($values['month_days'] ?? null) ?: self::defaultMonthDays(DateOnly::parse($next)) : null,
            'amount_minor' => $amount->minor(),
            'about' => (bool) ($values['about'] ?? false),
            'next_date' => $nextText,
            'anchor_day' => $anchor === null ? null : max(1, min(31, (int) $anchor)),
        ]);
    }

    /** Twice a month from one date: that day and fifteen days on ("1,16"), or the 15th and the last day. */
    private static function defaultMonthDays(CarbonImmutable $date): string
    {
        $day = $date->isLastOfMonth() ? 31 : (int) $date->format('j');

        return match (true) {
            $day === 31 || $day === 15 => '15,31',
            $day <= 15 => $day.','.($day + 15),
            default => ($day - 15).','.$day,
        };
    }
}
