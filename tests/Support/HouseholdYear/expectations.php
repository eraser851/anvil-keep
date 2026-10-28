<?php

/*
 * The Moreno household's year, worked out by hand: Keep 0.2's expected
 * figures for the twelve-month fixture (KEEP_0.2_PLAN.md, step 2).
 *
 * This script uses none of Keep's classes and no framework: it reads
 * year.json (November 2025 to September 2026) and ../HouseholdRows.php
 * (October 2026, the 0.1 fixture) and does its own arithmetic on whole
 * cents. Run it after changing year.json:
 *
 *     php tests/Support/HouseholdYear/expectations.php          writes expected.json
 *     php tests/Support/HouseholdYear/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array (the suite compares
 * them with expected.json, and with what Keep's own code works out).
 *
 * The rules it follows, as approved in the 0.2 plan (V1 to V10), with the
 * details the plan left open written down here:
 *
 * - Money out is minus. A transfer (both sides) is never spending or income.
 * - Actuals, "today": as Keep 0.1 counts a month (Balances::spendingMonth):
 *   a transaction's whole amount in its one category; a refund (plus amount)
 *   in a money-out category lowers that category; uncategorized money on its
 *   own line, on the side its sign says.
 * - Actuals, 0.2: the same, except that a split transaction counts each line
 *   in its own category (the intended splits are in year.json's "split" and
 *   "october_splits").
 * - Budget (V1, V2): an amount per money-out category from the first budget
 *   month; a month that sets nothing copies the month before. A category
 *   retired during a month keeps that month and drops out from the next.
 *   Rollover categories carry what is left, or overspent, into the next
 *   month's available; the others start each month fresh. "Not budgeted" is
 *   a money-out category with spending (not zero) and no amount. Months
 *   before the first budget have actuals only.
 * - Envelope mode (V3): every budgeted category rolls over; each month
 *   assigns the budget's amounts plus envelope.extra; moves change two
 *   categories' available amounts; "To assign" = the month's money in (the
 *   money-in categories, split lines counted; money in that needs a category
 *   is not counted until it has one) + last month's To assign - what is
 *   assigned this month. A retired category's money returns to To assign in
 *   the month it drops out.
 * - Recurring detection (V8), over every transaction that is not a transfer,
 *   up to today:
 *   - grouped by payee and direction, where the payee is the one a person
 *     set (a rename, or a transaction typed by hand), or else the tidy name
 *     of the bank's text (year.json "tidy");
 *   - a run is the longest stretch of occurrences ending with the latest one
 *     that keeps a rhythm: weekly and every two weeks within 1 day of the
 *     run's own 7- or 14-day schedule; monthly, quarterly and yearly within
 *     4, 7 and 10 days of the previous occurrence plus 1, 3 or 12 calendar
 *     months (the day kept, or the month's last day);
 *   - twice a month (mockup question VM6, approved October 27): neighbours 8
 *     to 22 days apart, each within 4 days of the one before the previous
 *     plus one calendar month (an occurrence on a month's last day steps to
 *     the next month's last day); the next date is the one before the latest
 *     plus one month; a year is 24 of them;
 *   - proposed when the run has 3 occurrences (2 for yearly), its largest
 *     amount is at most twice its smallest, and it has not ended (two
 *     expected dates have not both passed, give or take the tolerance);
 *   - the amount is the last one when the last three are equal; otherwise
 *     "about" the average of the last three, rounded half up to the cent;
 *   - the next date is the latest occurrence plus one step (twice a month:
 *     see above);
 *   - a price change is the last change between two neighbouring amounts of
 *     a run whose last three are equal;
 *   - the kind: money in is income, Fun > Subscriptions is a subscription,
 *     anything else a bill.
 * - Subscriptions (V9): the active confirmed items of kind subscription;
 *   annual = amount x 52, 26, 12, 4 or 1; monthly = annual / 12, rounded half
 *   up; the yearly total is the sum of the annual amounts.
 * - The bill calendar (V10): each active confirmed item's expected dates in
 *   the month; paid when a transaction with the item's payee (or, for a
 *   transfer item, a transfer from its account to the item's other account)
 *   is within 5 days and within 20% of the amount (50% when "about");
 *   otherwise "not seen yet" once the date has passed, else "due".
 */

$year = (static function (): array {
    $here = __DIR__;
    $data = json_decode((string) file_get_contents($here.'/year.json'), true, 512, JSON_THROW_ON_ERROR);
    $october = require $here.'/../HouseholdRows.php';
    $today = $data['today'];

    // ---------- small helpers ----------
    $kindOf = static fn (?string $category): ?string => $category === null ? null : (str_starts_with($category, 'Income ›') ? 'in' : 'out');
    $halfUp = static function (int $sum, int $count): int {
        $sign = $sum < 0 ? -1 : 1;
        $abs = abs($sum);

        return $sign * intdiv(2 * $abs + $count, 2 * $count);
    };
    $days = static fn (string $date): int => intdiv((int) (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))->getTimestamp(), 86400);
    $addDays = static fn (string $date, int $n): string => (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $addMonths = static function (string $date, int $n): string {
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        $total = $y * 12 + ($m - 1) + $n;
        $y2 = intdiv($total, 12);
        $m2 = $total % 12 + 1;
        $last = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y2, $m2), new DateTimeZone('UTC')))->format('t');

        return sprintf('%04d-%02d-%02d', $y2, $m2, min($d, $last));
    };
    $months = [];
    for ($k = 0; $k < 12; $k++) {
        $months[] = substr($addMonths('2025-11-01', $k), 0, 7);
    }
    $monthEnd = static function (string $month) use ($addMonths, $addDays): string {
        return $addDays($addMonths($month.'-01', 1), -1);
    };

    // ---------- every transaction, both sides of every transfer ----------
    $ledger = [];
    $add = static function (array $t) use (&$ledger): void {
        $t['id'] = count($ledger) + 1;
        $ledger[] = $t;
    };
    $payeeKey = static function (?string $bank, string $payee) use ($data): string {
        if ($bank === null || $payee !== $bank) {
            return $payee; // typed by hand, or renamed by a person
        }

        return $data['tidy'][$bank] ?? throw new RuntimeException("No tidy payee for {$bank}");
    };
    $octoberSplits = [];
    foreach ($data['october_splits'] as $s) {
        $octoberSplits[$s['date'].'|'.$s['account'].'|'.$s['bank'].'|'.$s['amount']] = $s['split'];
    }

    foreach ($data['rows'] as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'payee' => $r['payee'], 'key' => $payeeKey($r['bank'], $r['payee']), 'amount' => $r['amount'], 'category' => $r['category'], 'split' => $r['split'] ?? null, 'transfer' => null]);
    }
    foreach ($data['from_files'] as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'payee' => $r['payee'], 'key' => $payeeKey($r['bank'], $r['payee']), 'amount' => $r['amount'], 'category' => $r['category'], 'split' => null, 'transfer' => null]);
    }
    foreach ($data['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['account'], 'bank' => $t['bank'], 'payee' => $t['bank'], 'key' => $payeeKey($t['bank'], $t['bank']), 'amount' => $t['amount'], 'category' => null, 'split' => null, 'transfer' => $t['other']]);
        $otherPayee = $t['other_bank'] ?? $t['other_payee'];
        $add(['date' => $t['other_date'], 'account' => $t['other'], 'bank' => $t['other_bank'], 'payee' => $otherPayee, 'key' => $t['other_bank'] === null ? $otherPayee : $payeeKey($t['other_bank'], $t['other_bank']), 'amount' => -$t['amount'], 'category' => null, 'split' => null, 'transfer' => $t['account']]);
    }
    // The Visa's September payment: its card side comes from the 0.1 September QFX file.
    foreach ($october['rows'] as $r) {
        $split = $octoberSplits[$r['date'].'|'.$r['account'].'|'.$r['bank'].'|'.$r['amount']] ?? null;
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'payee' => $r['payee'], 'key' => $payeeKey($r['bank'], $r['payee']), 'amount' => $r['amount'], 'category' => $r['category'], 'split' => $split, 'transfer' => null]);
    }
    foreach ($october['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['from'], 'bank' => $t['from_bank'], 'payee' => $t['from_bank'], 'key' => $payeeKey($t['from_bank'], $t['from_bank']), 'amount' => -$t['amount'], 'category' => null, 'split' => null, 'transfer' => $t['to']]);
        $bank = $t['to_source'] === 'marked' ? null : $t['to_payee'];
        $add(['date' => $t['to_date'], 'account' => $t['to'], 'bank' => $bank, 'payee' => $t['to_payee'], 'key' => $bank === null ? $t['to_payee'] : $payeeKey($bank, $bank), 'amount' => $t['amount'], 'category' => null, 'split' => null, 'transfer' => $t['from']]);
    }
    usort($ledger, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

    $accounts = array_keys($data['opening']);

    // ---------- balances ----------
    $balanceOn = static function (string $account, string $day) use ($ledger, $data): int {
        $balance = $data['opening'][$account];
        foreach ($ledger as $t) {
            if ($t['account'] === $account && $t['date'] <= $day) {
                $balance += $t['amount'];
            }
        }

        return $balance;
    };
    $balances = [];
    foreach (array_merge(['2025-10'], array_slice($months, 0, 11)) as $month) {
        $day = $monthEnd($month);
        foreach ($accounts as $account) {
            $balances[$day][$account] = $balanceOn($account, $day);
        }
    }
    foreach ($accounts as $account) {
        $balances[$today][$account] = $balanceOn($account, $today);
    }

    // ---------- actuals ----------
    $lines = static function (array $t, bool $splits): array {
        if ($splits && $t['split'] !== null) {
            $sum = array_sum(array_column($t['split'], 1));
            if ($sum !== $t['amount']) {
                throw new RuntimeException("The split lines of {$t['date']} {$t['payee']} add up to {$sum}, not {$t['amount']}.");
            }

            return array_map(static fn (array $l): array => [$l[0], $l[1]], $t['split']);
        }

        return [[$t['category'], $t['amount']]];
    };
    $actuals = static function (string $month, bool $splits) use ($ledger, $lines, $kindOf): array {
        $by = [];
        $needsIn = 0;
        $needsOut = 0;
        foreach ($ledger as $t) {
            if ($t['transfer'] !== null || ! str_starts_with($t['date'], $month)) {
                continue;
            }
            foreach ($lines($t, $splits) as [$category, $amount]) {
                if ($category === null) {
                    $amount > 0 ? $needsIn += $amount : $needsOut -= $amount;

                    continue;
                }
                $by[$category] = ($by[$category] ?? 0) + $amount;
            }
        }
        $out = [];
        $in = [];
        foreach ($by as $category => $net) {
            if ($kindOf($category) === 'out') {
                $out[$category] = -$net;
            } else {
                $in[$category] = $net;
            }
        }
        ksort($out);
        ksort($in);

        return [
            'out' => $out,
            'in' => $in,
            'needs_category_out' => $needsOut,
            'needs_category_in' => $needsIn,
            'total_out' => array_sum($out) + $needsOut,
            'total_in' => array_sum($in) + $needsIn,
        ];
    };
    $actualsToday = [];
    $actuals02 = [];
    foreach ($months as $month) {
        $actualsToday[$month] = $actuals($month, false);
        $actuals02[$month] = $actuals($month, true);
    }

    // ---------- budget (classic) ----------
    $budget = $data['budget'];
    $retired = ['Fun › Video rentals' => '2026-08-02'];
    $inMonth = static fn (string $category, string $month): bool => ! isset($retired[$category]) || $month <= substr($retired[$category], 0, 7);
    $amounts = [];
    $current = [];
    foreach ($months as $month) {
        if ($month < $budget['first_month']) {
            continue;
        }
        foreach ($budget['set'][$month] ?? [] as $category => $amount) {
            $current[$category] = $amount;
        }
        $amounts[$month] = array_filter($current, static fn (int $a, string $c): bool => $a > 0 && $inMonth($c, $month), ARRAY_FILTER_USE_BOTH);
    }
    $expectedIn = [];
    $currentIn = [];
    foreach ($months as $month) {
        if ($month < $budget['first_month']) {
            continue;
        }
        foreach ($budget['expected_in'][$month] ?? [] as $category => $amount) {
            $currentIn[$category] = $amount;
        }
        $expectedIn[$month] = $currentIn;
    }

    $group = static fn (string $category): string => explode(' › ', $category)[0];
    $classic = [];
    $carry = [];
    foreach ($months as $month) {
        $actual = $actuals02[$month];
        if (! isset($amounts[$month])) {
            $classic[$month] = ['budgeted' => false];

            continue;
        }
        $categories = [];
        foreach ($amounts[$month] as $category => $amount) {
            $rolls = in_array($category, $budget['rollover'], true);
            $carriedIn = $rolls ? ($carry[$category] ?? 0) : 0;
            $available = $amount + $carriedIn;
            $spent = $actual['out'][$category] ?? 0;
            $left = $available - $spent;
            $categories[$category] = ['budgeted' => $amount, 'rollover' => $rolls, 'carried_in' => $carriedIn, 'available' => $available, 'actual' => $spent, 'left' => $left, 'carried_out' => $rolls ? $left : 0];
        }
        foreach ($categories as $category => $c) {
            if ($c['rollover']) {
                $carry[$category] = $c['carried_out'];
            }
        }
        $groups = [];
        foreach ($categories as $category => $c) {
            $g = $group($category);
            $groups[$g] ??= ['budgeted' => 0, 'available' => 0, 'actual' => 0, 'left' => 0];
            foreach (['budgeted', 'available', 'actual', 'left'] as $field) {
                $groups[$g][$field] += $c[$field];
            }
        }
        $notBudgeted = [];
        foreach ($actual['out'] as $category => $spent) {
            if (! isset($categories[$category]) && $spent !== 0) {
                $notBudgeted[$category] = $spent;
            }
        }
        $over = array_keys(array_filter($categories, static fn (array $c): bool => $c['left'] < 0));
        $income = [];
        foreach ($expectedIn[$month] as $category => $amount) {
            $income[$category] = ['expected' => $amount, 'actual' => $actual['in'][$category] ?? 0];
        }
        $classic[$month] = [
            'budgeted' => true,
            'categories' => $categories,
            'groups' => $groups,
            'not_budgeted' => $notBudgeted,
            'needs_category_out' => $actual['needs_category_out'],
            'over' => $over,
            'income' => $income,
            'total_budgeted' => array_sum(array_column($categories, 'budgeted')),
            'total_available' => array_sum(array_column($categories, 'available')),
            'total_actual_budgeted' => array_sum(array_column($categories, 'actual')),
            'total_left' => array_sum(array_column($categories, 'left')),
            'total_not_budgeted' => array_sum($notBudgeted),
            'total_out' => $actual['total_out'],
        ];
    }

    // ---------- envelope mode ----------
    $envelope = $data['envelope'];
    $env = [];
    $toAssign = 0;
    $available = [];
    foreach ($months as $month) {
        if (! isset($amounts[$month])) {
            $env[$month] = ['envelope' => false];

            continue;
        }
        $actual = $actuals02[$month];
        $moneyIn = array_sum($actual['in']);
        $assign = $amounts[$month];
        foreach ($envelope['extra'][$month] ?? [] as $category => $amount) {
            $assign[$category] = ($assign[$category] ?? 0) + $amount;
        }
        // A category that dropped out gives its money back.
        $returned = 0;
        foreach (array_keys($available) as $category) {
            if (! isset($amounts[$month][$category]) && ! $inMonth($category, $month)) {
                $returned += $available[$category];
                unset($available[$category]);
            }
        }
        $moved = [];
        $monthMoves = [];
        foreach ($envelope['moves'] as $move) {
            if (str_starts_with($move['date'], $month)) {
                $moved[$move['from']] = ($moved[$move['from']] ?? 0) - $move['amount'];
                $moved[$move['to']] = ($moved[$move['to']] ?? 0) + $move['amount'];
                $monthMoves[] = $move;
            }
        }
        $assigned = array_sum($assign);
        $carriedIn = $toAssign;
        $toAssign = $moneyIn + $carriedIn + $returned - $assigned;
        $categories = [];
        $names = array_unique(array_merge(array_keys($available), array_keys($assign), array_keys($moved), array_keys(array_filter($actual['out'], static fn (int $v): bool => $v !== 0))));
        sort($names);
        foreach ($names as $category) {
            $in = $available[$category] ?? 0;
            $spent = $actual['out'][$category] ?? 0;
            $end = $in + ($assign[$category] ?? 0) + ($moved[$category] ?? 0) - $spent;
            $categories[$category] = ['carried_in' => $in, 'assigned' => $assign[$category] ?? 0, 'moved' => $moved[$category] ?? 0, 'actual' => $spent, 'available' => $end];
            $available[$category] = $end;
        }
        $env[$month] = [
            'envelope' => true,
            'money_in' => $moneyIn,
            'needs_category_in' => $actual['needs_category_in'],
            'to_assign_carried_in' => $carriedIn,
            'returned' => $returned,
            'assigned' => $assigned,
            'to_assign' => $toAssign,
            'moves' => $monthMoves,
            'categories' => $categories,
            'overspent' => array_keys(array_filter($categories, static fn (array $c): bool => $c['available'] < 0)),
        ];
    }

    // ---------- recurring detection ----------
    $rhythms = [
        'weekly' => ['days' => 7, 'tolerance' => 1, 'least' => 3, 'factor' => 52],
        'every-two-weeks' => ['days' => 14, 'tolerance' => 1, 'least' => 3, 'factor' => 26],
        'twice-a-month' => ['half' => true, 'tolerance' => 4, 'least' => 3, 'factor' => 24],
        'monthly' => ['months' => 1, 'tolerance' => 4, 'least' => 3, 'factor' => 12],
        'quarterly' => ['months' => 3, 'tolerance' => 7, 'least' => 3, 'factor' => 4],
        'yearly' => ['months' => 12, 'tolerance' => 10, 'least' => 2, 'factor' => 1],
    ];
    $step = static fn (string $date, array $r): string => isset($r['days']) ? $addDays($date, $r['days']) : $addMonths($date, $r['months']);
    // Twice a month: one calendar month on from an occurrence, a month's last day to the next month's last day.
    $monthOn = static function (string $date) use ($addMonths, $addDays): string {
        $isLast = substr($addDays($date, 1), 8, 2) === '01';

        return $isLast ? $addDays($addMonths(substr($date, 0, 8).'01', 2), -1) : $addMonths($date, 1);
    };
    $run = static function (array $dates, array $r) use ($days, $step, $monthOn): int {
        $n = count($dates);
        if (isset($r['half'])) {
            $length = 1;
            for ($k = $n - 1; $k > 0; $k--) {
                $gap = $days($dates[$k]) - $days($dates[$k - 1]);
                if ($gap < 8 || $gap > 22 || ($k >= 2 && abs($days($dates[$k]) - $days($monthOn($dates[$k - 2]))) > $r['tolerance'])) {
                    break;
                }
                $length++;
            }

            return $length;
        }
        if (isset($r['days'])) {
            for ($i = 0; $i < $n; $i++) {
                $fits = true;
                for ($k = $i; $k < $n; $k++) {
                    if (abs($days($dates[$k]) - $days($dates[$i]) - ($k - $i) * $r['days']) > $r['tolerance']) {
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
            if (abs($days($dates[$k]) - $days($step($dates[$k - 1], $r))) > $r['tolerance']) {
                break;
            }
            $length++;
        }

        return $length;
    };

    $groups = [];
    foreach ($ledger as $t) {
        if ($t['transfer'] !== null || $t['date'] > $today) {
            continue;
        }
        $groups[$t['key'].'|'.($t['amount'] < 0 ? 'out' : 'in')][] = $t;
    }
    ksort($groups);
    $proposals = [];
    $notProposed = [];
    foreach ($groups as $id => $list) {
        [$key, $direction] = explode('|', $id);
        $dates = array_column($list, 'date');
        $best = null;
        foreach ($rhythms as $name => $r) {
            $length = $run($dates, $r);
            if ($length >= $r['least'] && ($best === null || $length > $best[1])) {
                $best = [$name, $length];
            }
        }
        $count = count($list);
        if ($best === null) {
            if ($count >= 2) {
                $notProposed[$id] = ['payee' => $key, 'direction' => $direction, 'seen' => $count, 'reason' => 'no rhythm'];
            }

            continue;
        }
        [$name, $length] = $best;
        $r = $rhythms[$name];
        $runList = array_slice($list, $count - $length);
        $abs = array_map(static fn (array $t): int => abs($t['amount']), $runList);
        $last = end($runList);
        if (isset($r['half'])) {
            $next = $monthOn($runList[count($runList) - 2]['date']);
            $afterNext = $monthOn($last['date']);
        } else {
            $next = $step($last['date'], $r);
            $afterNext = $step($next, $r);
        }
        $ended = $days($today) > $days($afterNext) + $r['tolerance'];
        if (max($abs) > 2 * min($abs)) {
            $notProposed[$id] = ['payee' => $key, 'direction' => $direction, 'seen' => $count, 'reason' => 'amounts vary', 'rhythm' => $name, 'run' => $length, 'smallest' => min($abs), 'largest' => max($abs)];

            continue;
        }
        if ($ended) {
            $notProposed[$id] = ['payee' => $key, 'direction' => $direction, 'seen' => $count, 'reason' => 'ended', 'rhythm' => $name, 'run' => $length, 'last' => $last['date']];

            continue;
        }
        $lastThree = array_slice(array_column($runList, 'amount'), -3);
        $exact = count(array_unique($lastThree)) === 1;
        $amount = $exact ? $last['amount'] : $halfUp(array_sum($lastThree), count($lastThree));
        $change = null;
        if ($exact) {
            $amountsInRun = array_column($runList, 'amount');
            for ($k = count($amountsInRun) - 1; $k > 0; $k--) {
                if ($amountsInRun[$k] !== $amountsInRun[$k - 1]) {
                    $change = ['from' => $amountsInRun[$k - 1], 'to' => $amountsInRun[$k], 'date' => $runList[$k]['date']];
                    break;
                }
            }
        }
        $category = $last['split'] !== null ? $last['category'] : $last['category'];
        $kind = $direction === 'in' ? 'income' : ($category === 'Fun › Subscriptions' ? 'subscription' : 'bill');
        $proposals[] = [
            'payee' => $key,
            'kind' => $kind,
            'category' => $category,
            'account' => $last['account'],
            'rhythm' => $name,
            'seen' => $length,
            'first' => $runList[0]['date'],
            'last' => $last['date'],
            'amount' => $amount,
            'about' => ! $exact,
            'next' => $next,
            'not_seen_yet' => $next < $today,
            'price_change' => $change,
        ];
    }
    usort($proposals, static fn (array $a, array $b): int => [$a['next'], $a['payee']] <=> [$b['next'], $b['payee']]);
    // Seen once, and yearly: detection needs two sightings, so these are added by hand.
    foreach ($groups as $id => $list) {
        if (count($list) === 1 && in_array(explode('|', $id)[0], ['Amazon Prime', 'California DMV', 'Apple.com/Bill'], true)) {
            $notProposed[$id] = ['payee' => explode('|', $id)[0], 'direction' => explode('|', $id)[1], 'seen' => 1, 'reason' => 'seen once'];
        }
    }
    ksort($notProposed);
    $transfersSeen = [];
    foreach ($ledger as $t) {
        if ($t['transfer'] !== null && $t['amount'] < 0) {
            $k = $t['key'].' ('.$t['account'].' to '.$t['transfer'].')';
            $transfersSeen[$k] = ($transfersSeen[$k] ?? 0) + 1;
        }
    }
    ksort($transfersSeen);

    // ---------- subscriptions ----------
    $subs = [];
    $yearly = 0;
    $priceChanges = [];
    foreach ($proposals as $p) {
        if ($p['price_change'] !== null) {
            $priceChanges[$p['payee']] = $p['price_change'];
        }
    }
    foreach ($data['recurring'] as $item) {
        if ($item['kind'] !== 'subscription') {
            continue;
        }
        $factor = $rhythms[$item['rhythm']]['factor'];
        $annual = abs($item['amount']) * $factor;
        $entry = [
            'name' => $item['name'],
            'rhythm' => $item['rhythm'],
            'amount' => abs($item['amount']),
            'monthly' => $halfUp($annual, 12),
            'annual' => $annual,
            'status' => $item['status'],
            'next' => $item['next'],
            'price_rise' => isset($priceChanges[$item['payee']]) && abs($priceChanges[$item['payee']]['to']) > abs($priceChanges[$item['payee']]['from']) ? $priceChanges[$item['payee']] : null,
            'review' => $item['review'] ?? false,
            'not_seen_yet' => $item['status'] === 'active' && $item['next'] !== null && $item['next'] < $today,
        ];
        $subs[] = $entry;
        if ($item['status'] === 'active') {
            $yearly += $annual;
        }
    }
    $subscriptions = [
        'items' => $subs,
        'yearly_total' => $yearly,
        'monthly_total' => $halfUp($yearly, 12),
        'count_active' => count(array_filter($subs, static fn (array $s): bool => $s['status'] === 'active')),
    ];

    // ---------- the bill calendar, October 2026 ----------
    $calendar = [];
    $occurrences = static function (array $item, string $from, string $to) use ($rhythms, $addDays, $addMonths): array {
        if ($item['status'] !== 'active' || $item['next'] === null) {
            return [];
        }
        $r = $rhythms[$item['rhythm']];
        $dates = [];
        // Back from the next date to the start of the range, then forward to its end.
        $d = $item['next'];
        $k = 0;
        while ($d >= $from) {
            $k++;
            $d = isset($r['days']) ? $addDays($item['next'], -$k * $r['days']) : $addMonths($item['next'], -$k * $r['months']);
        }
        while ($d <= $to) {
            if ($d >= $from) {
                $dates[] = $d;
            }
            $k--;
            $d = isset($r['days']) ? $addDays($item['next'], -$k * $r['days']) : $addMonths($item['next'], -$k * $r['months']);
        }

        return $dates;
    };
    $match = static function (array $item, string $date) use ($ledger, $days): ?array {
        $tolerance = $item['about'] ? 50 : 20;
        $best = null;
        foreach ($ledger as $t) {
            if (abs($days($t['date']) - $days($date)) > 5 || $t['account'] !== $item['account']) {
                continue;
            }
            $isTransferItem = isset($item['transfer_to']);
            if ($isTransferItem ? $t['transfer'] !== $item['transfer_to'] : ($t['transfer'] !== null || $t['key'] !== $item['payee'])) {
                continue;
            }
            if (($t['amount'] < 0) !== ($item['amount'] < 0) || abs(abs($t['amount']) - abs($item['amount'])) * 100 > abs($item['amount']) * $tolerance) {
                continue;
            }
            $distance = abs($days($t['date']) - $days($date));
            if ($best === null || $distance < $best[0]) {
                $best = [$distance, $t];
            }
        }

        return $best === null ? null : ['date' => $best[1]['date'], 'amount' => $best[1]['amount']];
    };
    foreach ($data['recurring'] as $item) {
        foreach ($occurrences($item, '2026-10-01', '2026-10-31') as $date) {
            $paid = $match($item, $date);
            $calendar[] = [
                'date' => $date,
                'name' => $item['name'],
                'kind' => $item['kind'],
                'transfer' => isset($item['transfer_to']),
                'expected' => $item['amount'],
                'about' => $item['about'],
                'status' => $paid !== null ? 'paid' : ($date < $today ? 'not seen yet' : 'due'),
                'paid' => $paid,
            ];
        }
    }
    usort($calendar, static fn (array $a, array $b): int => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);
    $next30 = ['from' => $addDays($today, 1), 'to' => $addDays($today, 30), 'items' => [], 'out' => 0, 'in' => 0, 'transfers_out' => 0];
    $next7 = [];
    foreach ($data['recurring'] as $item) {
        foreach ($occurrences($item, $next30['from'], $next30['to']) as $date) {
            $next30['items'][] = ['date' => $date, 'name' => $item['name'], 'amount' => $item['amount'], 'about' => $item['about'], 'transfer' => isset($item['transfer_to'])];
            if (isset($item['transfer_to'])) {
                $next30['transfers_out'] += -$item['amount'];
            } elseif ($item['amount'] < 0) {
                $next30['out'] += -$item['amount'];
            } else {
                $next30['in'] += $item['amount'];
            }
            if ($date <= $addDays($today, 7) && $item['amount'] < 0) {
                $next7[] = ['date' => $date, 'name' => $item['name'], 'amount' => $item['amount'], 'about' => $item['about'], 'transfer' => isset($item['transfer_to'])];
            }
        }
    }
    usort($next30['items'], static fn (array $a, array $b): int => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);
    usort($next7, static fn (array $a, array $b): int => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);

    // ---------- Home, October 24 ----------
    $october02 = $classic['2026-10'];
    $home = [
        'budget' => [
            'budgeted' => $october02['total_budgeted'],
            'spent_in_budgeted' => $october02['total_actual_budgeted'],
            'spent_all' => $october02['total_out'],
            'left' => $october02['total_left'],
            'over' => array_map(static fn (string $c): array => ['category' => $c, 'over_by' => -$october02['categories'][$c]['left']], $october02['over']),
        ],
        'bills_next_7_days' => $next7,
        'not_seen_yet' => array_values(array_filter($calendar, static fn (array $c): bool => $c['status'] === 'not seen yet')),
    ];

    // ---------- shape ----------
    $shape = ['rows_by_month' => [], 'transfers_by_month' => [], 'transactions_by_account' => []];
    foreach ($months as $month) {
        $shape['rows_by_month'][$month] = count(array_filter($ledger, static fn (array $t): bool => $t['transfer'] === null && str_starts_with($t['date'], $month)));
        $shape['transfers_by_month'][$month] = count(array_filter($ledger, static fn (array $t): bool => $t['transfer'] !== null && $t['amount'] < 0 && str_starts_with($t['date'], $month)));
    }
    foreach ($accounts as $account) {
        $shape['transactions_by_account'][$account] = count(array_filter($ledger, static fn (array $t): bool => $t['account'] === $account));
    }

    return [
        'about' => 'Worked out by tests/Support/HouseholdYear/expectations.php from year.json and HouseholdRows.php, without Keep\'s code. Cents; money out is minus in balances, plus in spending.',
        'today' => $today,
        'shape' => $shape,
        'balances' => $balances,
        'actuals_today' => $actualsToday,
        'actuals' => $actuals02,
        'budget' => $classic,
        'envelope' => $env,
        'detection' => ['proposals' => $proposals, 'not_proposed' => array_values($notProposed), 'transfers_left_out' => $transfersSeen],
        'subscriptions' => $subscriptions,
        'calendar_october' => $calendar,
        'next_30_days' => $next30,
        'home' => $home,
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($year, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        echo "PASS: expected.json is current.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target."\n";
}

return $year;
