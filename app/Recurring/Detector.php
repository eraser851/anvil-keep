<?php

namespace App\Recurring;

use App\Budget\BudgetService;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Payees\TidyNames;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Recurring detection (Keep 0.2, plan decision V8; mockup questions VM5 to
 * VM8). Over every transaction that is not a transfer, from 25 months ago
 * to today (Keep 0.3, plan decision W5):
 *
 * - grouped by payee and direction: the payee a person (or a rule) set, or
 *   else the bank's text tidied;
 * - a run is the longest stretch of occurrences ending with the latest one
 *   that keeps a rhythm: every week and every two weeks within 1 day of the
 *   run's own schedule; monthly, every three months and every year within 4,
 *   7 and 10 days of the previous one plus 1, 3 or 12 calendar months; twice
 *   a month with neighbours 8 to 22 days apart, each within 4 days of the one
 *   before the previous plus a month;
 * - proposed when the run has three occurrences (two for yearly), its
 *   largest amount is at most twice its smallest, and it has not ended (two
 *   expected dates have not both passed);
 * - the amount is the last one when the last three are equal, otherwise
 *   "about" their average, rounded half up to the cent; the next date is the
 *   latest plus one step;
 * - a price change is the last change between neighbouring amounts of a run
 *   whose last three are equal;
 * - the kind: money in is income, a category named Subscriptions makes a
 *   subscription, anything else is a bill.
 *
 * Transfers are left out: a card payment or a loan payment is added by hand
 * if you want it on the calendar (VM5). These rules, against the twelve-month
 * fixture, find every recurring item and nothing else
 * (tests/Support/HouseholdYear/expectations.php works out the same).
 */
final class Detector
{
    /** How many months back detection reads (plan decision W5). */
    public const MONTHS = 25;

    /** @var array<string, string> */
    private array $tidy = [];

    /**
     * Every group's verdict: the proposals, and what was left out with the reason.
     *
     * @return array{proposals: list<Proposal>, not_proposed: list<array{payee: string, direction: string, seen: int, reason: string, rhythm?: string, last?: string}>}
     */
    public function analyze(DateTimeInterface|string $today): array
    {
        $today = DateOnly::parse($today);
        $groups = [];

        $transactions = Transaction::query()
            ->with(['category.group', 'splits.category.group'])
            ->whereNull('transfer_peer_id')
            ->whereNull('investment_activity_id')
            ->whereBetween('date', [$today->subMonthsNoOverflow(self::MONTHS)->format('Y-m-d'), $today->format('Y-m-d')])
            ->whereIn('account_id', Account::query()->active()->select('id'))
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            $groups[self::keyOf($transaction, $this->tidy).'|'.($transaction->amount_minor < 0 ? 'out' : 'in')][] = $transaction;
        }

        ksort($groups, SORT_STRING);
        $proposals = [];
        $notProposed = [];

        foreach ($groups as $id => $list) {
            // The direction is after the last bar: a payee may have one of its own ("Pine|Oak Gym").
            $payee = substr($id, 0, (int) strrpos($id, '|'));
            $direction = substr($id, (int) strrpos($id, '|') + 1);
            $dates = array_map(static fn (Transaction $t): CarbonImmutable => $t->date, $list);
            $best = null;

            foreach (Rhythm::detected() as $rhythm) {
                $length = self::run($dates, $rhythm);

                if ($length >= $rhythm->least() && ($best === null || $length > $best[1])) {
                    $best = [$rhythm, $length];
                }
            }

            $count = count($list);

            if ($best === null) {
                if ($count >= 2) {
                    $notProposed[] = ['payee' => $payee, 'direction' => $direction, 'seen' => $count, 'reason' => 'no rhythm'];
                }

                continue;
            }

            [$rhythm, $length] = $best;
            $run = array_slice($list, $count - $length);
            $sizes = array_map(static fn (Transaction $t): int => abs($t->amount_minor), $run);
            $last = $run[count($run) - 1];

            $anchor = null;

            if ($rhythm === Rhythm::TwiceAMonth) {
                $next = Rhythm::monthOn($run[count($run) - 2]->date);
                $afterNext = Rhythm::monthOn($last->date);
            } else {
                $anchor = $rhythm->months() === null ? null : self::anchorOf($run);
                $next = $rhythm->step($last->date, 1, $anchor);
                $afterNext = $rhythm->step($next, 1, $anchor);
            }

            if (max($sizes) > 2 * min($sizes)) {
                $notProposed[] = ['payee' => $payee, 'direction' => $direction, 'seen' => $count, 'reason' => 'amounts vary', 'rhythm' => $rhythm->value];

                continue;
            }

            if (self::days($today) > self::days($afterNext) + $rhythm->tolerance()) {
                $notProposed[] = ['payee' => $payee, 'direction' => $direction, 'seen' => $count, 'reason' => 'ended', 'rhythm' => $rhythm->value, 'last' => $last->date->format('Y-m-d')];

                continue;
            }

            $lastThree = array_map(static fn (Transaction $t): int => $t->amount_minor, array_slice($run, -3));
            $exact = count(array_unique($lastThree)) === 1;
            $amount = $exact ? $last->amount_minor : BudgetService::halfUp(array_sum($lastThree), count($lastThree));
            $change = null;

            if ($exact) {
                for ($k = count($run) - 1; $k > 0; $k--) {
                    if ($run[$k]->amount_minor !== $run[$k - 1]->amount_minor) {
                        $change = ['from' => $run[$k - 1]->amount(), 'to' => $run[$k]->amount(), 'date' => $run[$k]->date];

                        break;
                    }
                }
            }

            $category = self::categoryOf($last);
            $kind = $direction === 'in' ? 'income' : ($category !== null && $category->name === 'Subscriptions' ? 'subscription' : 'bill');

            $proposals[] = new Proposal(
                $payee,
                $direction,
                $kind,
                $category,
                $last->account_id,
                $rhythm,
                $length,
                $run[0]->date,
                $last->date,
                Money::ofMinor($amount),
                ! $exact,
                $next,
                $next->format('Y-m-d') < $today->format('Y-m-d'),
                $change,
                $rhythm === Rhythm::TwiceAMonth ? self::monthDays($run[count($run) - 2]->date, $last->date) : null,
                array_map(static fn (Transaction $t): int => $t->id, $run),
                $rhythm === Rhythm::TwiceAMonth ? null : $anchor,
            );
        }

        usort($proposals, static fn (Proposal $a, Proposal $b): int => [$a->next->format('Y-m-d'), $a->payee] <=> [$b->next->format('Y-m-d'), $b->payee]);

        return ['proposals' => $proposals, 'not_proposed' => $notProposed];
    }

    /**
     * The payee a transaction is grouped by: the one a person or a rule set,
     * or else the bank's text tidied.
     *
     * @param  array<string, string>  $cache
     */
    public static function keyOf(Transaction $transaction, array &$cache = []): string
    {
        if ($transaction->bank_text === null || $transaction->payee !== $transaction->bank_text) {
            return $transaction->payee;
        }

        return $cache[$transaction->bank_text] ??= TidyNames::tidy($transaction->bank_text);
    }

    /**
     * The day of the month a monthly run falls on (Keep 0.3): its last
     * occurrence's day, or, when that is a month's last day, the latest day
     * among the last three, so a bill on the 31st seen on February 28 is
     * expected on March 31.
     *
     * @param  list<Transaction>  $run
     */
    private static function anchorOf(array $run): int
    {
        $last = $run[count($run) - 1]->date;

        if (! $last->isLastOfMonth()) {
            return (int) $last->format('j');
        }

        return max(array_map(static fn (Transaction $t): int => (int) $t->date->format('j'), array_slice($run, -3)));
    }

    /** A split transaction's category is its largest line's. */
    private static function categoryOf(Transaction $transaction): ?Category
    {
        if ($transaction->splits->isNotEmpty()) {
            return $transaction->splits->sortByDesc(fn ($line): int => abs($line->amount_minor))->first()?->category;
        }

        return $transaction->category;
    }

    /** "15,31" for twice a month: the two days, 31 for a month's last day. */
    private static function monthDays(CarbonImmutable $a, CarbonImmutable $b): string
    {
        $days = array_map(static fn (CarbonImmutable $d): int => $d->isLastOfMonth() ? 31 : (int) $d->format('j'), [$a, $b]);
        sort($days);

        return implode(',', $days);
    }

    /**
     * How many of the latest occurrences keep the rhythm.
     *
     * @param  list<CarbonImmutable>  $dates  oldest first
     */
    private static function run(array $dates, Rhythm $rhythm): int
    {
        $n = count($dates);

        if ($rhythm === Rhythm::TwiceAMonth) {
            $length = 1;

            for ($k = $n - 1; $k > 0; $k--) {
                $gap = self::days($dates[$k]) - self::days($dates[$k - 1]);

                if ($gap < 8 || $gap > 22 || ($k >= 2 && abs(self::days($dates[$k]) - self::days(Rhythm::monthOn($dates[$k - 2]))) > $rhythm->tolerance())) {
                    break;
                }

                $length++;
            }

            return $length;
        }

        if ($rhythm->days() !== null) {
            // The longest stretch ending with the latest that keeps the run's own 7- or 14-day schedule.
            for ($i = 0; $i < $n; $i++) {
                $fits = true;

                for ($k = $i; $k < $n; $k++) {
                    if (abs(self::days($dates[$k]) - self::days($dates[$i]) - ($k - $i) * $rhythm->days()) > $rhythm->tolerance()) {
                        $fits = false;

                        break;
                    }
                }

                if ($fits) {
                    return $n - $i;
                }
            }

            return 1;
        }

        $length = 1;

        for ($k = $n - 1; $k > 0; $k--) {
            if (abs(self::days($dates[$k]) - self::days($rhythm->step($dates[$k - 1]))) > $rhythm->tolerance()) {
                break;
            }

            $length++;
        }

        return $length;
    }

    private static function days(CarbonImmutable $date): int
    {
        return intdiv($date->getTimestamp(), 86400);
    }
}
