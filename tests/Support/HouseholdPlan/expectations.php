<?php

/*
 * The Moreno household's 0.4 extension, worked out by hand: Keep 0.4's
 * expected figures for goals, the emergency-fund gauge, cash flow, the debt
 * planner and tracking (KEEP_0.4_PLAN.md, "Fixture additions", decision X14).
 *
 * This script uses none of Keep's classes and no framework. It reads
 * ../HouseholdYear/year.json (November 2025 to September 2026), its
 * expected.json (0.2's figures, only to cross-check), ../HouseholdRows.php
 * (October 2026, the 0.1 fixture) and plan.json beside it (the extension:
 * debt terms, two new debts, goals, the essential categories, the cash-flow
 * additions and a thirteenth month for tracking), and does its own
 * arithmetic on whole cents (PHP integers; no product here comes near their
 * limit). Run it after changing plan.json:
 *
 *     php tests/Support/HouseholdPlan/expectations.php          writes expected.json
 *     php tests/Support/HouseholdPlan/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array. Only 0.4's tests
 * use it; the year and its expectations are unchanged by it.
 *
 * Where the numbers come from. The extension was designed, and every figure
 * worked out, outside the repository before the build (November 16 to 18,
 * 2026): by an independent script, mockups/keep-0.4/figures/figures.cjs
 * beside this repository (no Keep code, BigInt cents), with three months of
 * every schedule and one of each other figure worked on paper
 * (mockups/keep-0.4/figures/SPOT_CHECKS.md), and approved with the mockups.
 * This script is a second, independent working of the same rules in PHP;
 * its output was compared with that script's out/figures.json, value by
 * value, when it was written (November 19, 2026). The suite also holds the
 * hand-worked figures themselves (HouseholdPlanExpectationsTest).
 *
 * The rules (the plan's decisions X2 to X13 as approved November 18, 2026):
 *
 * - R1 Money is whole cents; nothing touches money in floating point.
 * - R2 halfUp(n, d): n / d rounded half up, away from zero, to a whole cent
 *   (BudgetService::halfUp()'s rule): interest, percentage minimums, the
 *   gauge's average, a goal's pace and everyday spending.
 * - R3 Up to the cent, only for a goal's monthly amount needed (X3).
 * - R4 Down: a goal's percentage (whole percent) and the gauge's months
 *   covered (one decimal), so neither is overstated.
 * - R5 Interest, once per debt per month, on the exact product and before
 *   the payment: monthly = balance x APR / 1,200 (APR in percent); daily =
 *   balance x APR / 36,500 x the days in that calendar month (365 every
 *   year). A month uses a promotional rate when its last day is on or
 *   before the promotion's last day.
 * - R6 A percentage minimum: percent x the balance after that month's
 *   interest, half up; "plus interest" adds the month's (already rounded)
 *   interest; then the floor; then never more than the balance owed.
 * - R7 Everyday spending through day d = halfUp(total x d, 90); a day's
 *   amount is that less the day before's.
 * - R8 "About N months" and months to debt-free are whole months, up.
 * - The schedule: month 1 is the first full calendar month after the start;
 *   the monthly payment is month 1's minimums plus the extra, fixed; freed
 *   minimums stay in it; what is left after the minimums goes to the first
 *   debt in the order still owed, then the next, in the same month; a later
 *   month whose minimums are above the fixed amount pays them anyway and is
 *   marked; a schedule stops as "never paid off" after 600 months or when
 *   the total owed has not fallen for 12 months in a row (each month not
 *   lower than the month before). Snowball: smallest starting balance first,
 *   ties the higher regular APR, then the name; avalanche: the highest
 *   regular APR first, ties the smaller starting balance, then the name.
 */

$plan = (static function (): array {
    $here = __DIR__;
    $year = json_decode((string) file_get_contents($here.'/../HouseholdYear/year.json'), true, 512, JSON_THROW_ON_ERROR);
    $yearExpected = json_decode((string) file_get_contents($here.'/../HouseholdYear/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    $october = require $here.'/../HouseholdRows.php';
    $p = json_decode((string) file_get_contents($here.'/plan.json'), true, 512, JSON_THROW_ON_ERROR);
    $today = $p['today'];

    // ---------- money (R1 to R3) ----------
    $halfUp = static function (int $n, int $d): int {
        $q = intdiv(2 * abs($n) + $d, 2 * $d);

        return $n < 0 ? -$q : $q;
    };
    $ceilDiv = static fn (int $n, int $d): int => intdiv($n + $d - 1, $d);

    // ---------- dates ----------
    $utc = new DateTimeZone('UTC');
    $addDays = static fn (string $iso, int $n): string => (new DateTimeImmutable($iso, $utc))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $daysIn = static fn (int $y, int $m): int => (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), $utc))->format('t');
    $monthIndex = static fn (string $ym): int => (int) substr($ym, 0, 4) * 12 + (int) substr($ym, 5, 2) - 1;
    $addMonths = static function (string $ym, int $k) use ($monthIndex): string {
        $t = $monthIndex($ym) + $k;

        return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1);
    };
    $monthEnd = static fn (string $ym): string => sprintf('%s-%02d', $ym, $daysIn((int) substr($ym, 0, 4), (int) substr($ym, 5, 2)));
    $ymOf = static fn (string $iso): string => substr($iso, 0, 7);
    $clampDay = static fn (string $ym, int $day): string => sprintf('%s-%02d', $ym, min($day, $daysIn((int) substr($ym, 0, 4), (int) substr($ym, 5, 2))));
    $dayNumber = static fn (string $iso): int => intdiv((new DateTimeImmutable($iso, $utc))->getTimestamp(), 86400);

    // ---------- the ledger: every row of the year and October, both sides of each transfer ----------
    $acc = [];
    foreach ($october['accounts'] as $a) {
        $acc[$a['key']] = ['key' => $a['key'], 'name' => $a['name'], 'kind' => $a['kind'], 'institution' => $a['institution']];
    }
    foreach ($p['new_accounts'] as $a) {
        $acc[$a['key']] = ['key' => $a['key'], 'name' => $a['name'], 'kind' => $a['kind'], 'institution' => $a['institution'], 'opened' => $a['opened']];
    }
    $opening = $year['opening'];
    $ledger = [];
    $row = static fn (array $t): array => ['split' => null, 'transfer' => null, 'category' => null, ...$t];
    foreach ($year['rows'] as $r) {
        $ledger[] = $row(['date' => $r['date'], 'account' => $r['account'], 'payee' => $r['payee'], 'amount' => $r['amount'], 'category' => $r['category'], 'split' => $r['split'] ?? null]);
    }
    foreach ($year['from_files'] as $r) {
        $ledger[] = $row(['date' => $r['date'], 'account' => $r['account'], 'payee' => $r['payee'], 'amount' => $r['amount'], 'category' => $r['category']]);
    }
    foreach ($year['transfers'] as $t) {
        $ledger[] = $row(['date' => $t['date'], 'account' => $t['account'], 'payee' => $t['bank'], 'amount' => $t['amount'], 'transfer' => $t['other']]);
        $ledger[] = $row(['date' => $t['other_date'], 'account' => $t['other'], 'payee' => $t['other_payee'] ?? $t['other_bank'], 'amount' => -$t['amount'], 'transfer' => $t['account']]);
    }
    $octoberSplits = [];
    foreach ($year['october_splits'] as $s) {
        $octoberSplits[$s['date'].'|'.$s['account'].'|'.$s['bank'].'|'.$s['amount']] = $s['split'];
    }
    foreach ($october['rows'] as $r) {
        $ledger[] = $row(['date' => $r['date'], 'account' => $r['account'], 'payee' => $r['payee'], 'amount' => $r['amount'], 'category' => $r['category'], 'split' => $octoberSplits[$r['date'].'|'.$r['account'].'|'.$r['bank'].'|'.$r['amount']] ?? null]);
    }
    foreach ($october['transfers'] as $t) {
        $ledger[] = $row(['date' => $t['date'], 'account' => $t['from'], 'payee' => $t['from_bank'], 'amount' => -$t['amount'], 'transfer' => $t['to']]);
        $ledger[] = $row(['date' => $t['to_date'], 'account' => $t['to'], 'payee' => $t['to_payee'], 'amount' => $t['amount'], 'transfer' => $t['from']]);
    }
    // The two new debts: an opening balance on October 1, no transaction.
    $opened = [];
    foreach ($p['new_accounts'] as $a) {
        $opened[$a['key']] = ['date' => $a['opened'], 'amount' => $a['opening']];
    }
    // The thirteenth month (tracking only): kept apart, added on request.
    $m13 = [];
    foreach ($p['thirteenth_month']['rows'] as $r) {
        $m13[] = ['split' => null, 'transfer' => null, ...$r];
    }
    foreach ($p['thirteenth_month']['transfers'] as $t) {
        $m13[] = ['date' => $t['date'], 'account' => $t['from'], 'payee' => $t['name'], 'amount' => -$t['amount'], 'transfer' => $t['to'], 'category' => null, 'split' => null];
        $m13[] = ['date' => $t['date'], 'account' => $t['to'], 'payee' => $t['name'], 'amount' => $t['amount'], 'transfer' => $t['from'], 'category' => null, 'split' => null];
    }

    $balance = static function (string $account, string $date, bool $withM13 = false) use (&$ledger, &$m13, $opened, $opening): int {
        $b = isset($opened[$account]) ? ($opened[$account]['date'] <= $date ? $opened[$account]['amount'] : 0) : ($opening[$account] ?? 0);
        foreach ($ledger as $t) {
            if ($t['account'] === $account && $t['date'] <= $date) {
                $b += $t['amount'];
            }
        }
        if ($withM13) {
            foreach ($m13 as $t) {
                if ($t['account'] === $account && $t['date'] <= $date) {
                    $b += $t['amount'];
                }
            }
        }

        return $b;
    };

    // ---------- cross-checks against the year's own expectations ----------
    $checks = [];
    foreach ($yearExpected['balances'] as $day => $balances) {
        foreach ($balances as $account => $want) {
            $got = $balance($account, $day);
            $checks[] = ['what' => "balance {$account} {$day}", 'ok' => $got === $want, 'got' => $got, 'want' => $want];
        }
    }

    // Money out in a category in a month, as Spending counts it (split lines in their own
    // category, a refund lowering its category, transfers left out). Plus = spent.
    $categoryOut = static function (string $ym, string $category) use (&$ledger, $ymOf): int {
        $s = 0;
        foreach ($ledger as $t) {
            if ($t['transfer'] !== null || $ymOf($t['date']) !== $ym) {
                continue;
            }
            if ($t['split'] !== null) {
                foreach ($t['split'] as $line) {
                    if ($line[0] === $category) {
                        $s -= $line[1];
                    }
                }
            } elseif ($t['category'] === $category) {
                $s -= $t['amount'];
            }
        }

        return $s;
    };

    // ---------- recurring items: the year's, the extension's two new ones, its end date and skip ----------
    $steps = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];
    $nextDate = static function (array $item, string $iso) use ($addDays, $clampDay, $addMonths, $ymOf, $steps): string {
        if ($item['rhythm'] === 'every-two-weeks') {
            return $addDays($iso, 14);
        }
        if ($item['rhythm'] === 'weekly') {
            return $addDays($iso, 7);
        }

        return $clampDay($addMonths($ymOf($iso), $steps[$item['rhythm']]), (int) substr($item['next'], 8, 2));
    };
    $active = array_merge(array_values(array_filter($year['recurring'], static fn (array $r): bool => $r['status'] === 'active')), $p['cash_flow']['new_recurring']);
    $allItems = array_merge($active, array_values(array_filter($year['recurring'], static fn (array $r): bool => $r['status'] !== 'active')));

    // Which rows paid a recurring item (the fixture keeps no recurring_occurrences rows, so this
    // stands in for recurring_occurrences.transaction_id): the item's account and, for a transfer
    // item, a transfer out to its other account; otherwise a row whose payee starts with the first
    // two words of the item's payee, ignoring case ("VERIZON WIRELESS PAYMENTS" pays "Verizon Wireless").
    $payeeKey = static fn (string $payee): string => implode(' ', array_slice(preg_split('/\s+/u', mb_strtoupper($payee)), 0, 2));
    $paidRecurring = static function (array $t) use ($allItems, $payeeKey): ?string {
        foreach ($allItems as $item) {
            if ($item['account'] !== $t['account']) {
                continue;
            }
            if (($item['transfer_to'] ?? null) !== null) {
                if ($t['transfer'] === $item['transfer_to'] && $t['amount'] < 0) {
                    return $item['name'];
                }

                continue;
            }
            if ($t['transfer'] === null && str_starts_with(mb_strtoupper((string) $t['payee']), $payeeKey($item['payee']))) {
                return $item['name'];
            }
        }

        return null;
    };
    // The check: every October payment the year marks paid is found by this rule.
    foreach ($yearExpected['calendar_october'] as $c) {
        if (($c['paid'] ?? null) === null || $c['transfer']) {
            continue;
        }
        $item = array_values(array_filter($year['recurring'], static fn (array $r): bool => $r['name'] === $c['name']))[0];
        $found = null;
        foreach ($ledger as $t) {
            if ($t['account'] === $item['account'] && $t['date'] === $c['paid']['date'] && $t['amount'] === $c['paid']['amount'] && $t['transfer'] === null) {
                $found = $t;
                break;
            }
        }
        $checks[] = ['what' => "October payment of {$c['name']} found", 'ok' => $found !== null && $paidRecurring($found) === $c['name'], 'got' => $found !== null ? $paidRecurring($found) : null, 'want' => $c['name']];
    }

    // =========================================================================
    // A. GOALS (X2, X3) and B. THE GAUGE (X4)
    // =========================================================================
    $goalSaved = static function (array $g, string $date, bool $withM13 = false) use ($balance): int {
        if ($g['money'] === 'whole') {
            return $balance($g['account'], $date);
        }
        $s = 0;
        foreach ($g['entries'] as $e) {
            if ($e['date'] <= $date) {
                $s += $e['amount'];
            }
        }
        if ($withM13) {
            foreach ($g['thirteenth_month_entries'] ?? [] as $e) {
                if ($e['date'] <= $date) {
                    $s += $e['amount'];
                }
            }
        }

        return $s;
    };
    // X3: the months from next month to the target month, both counted; at least 1.
    $monthsLeft = static fn (string $on, string $target): ?int => $target < $on ? null : max(1, $monthIndex($ymOf($target)) - $monthIndex($ymOf($on)));
    $lastCompleteMonths = static function (string $on, int $n) use ($addMonths, $ymOf): array {
        $months = [];
        for ($i = 0; $i < $n; $i++) {
            $months[] = $addMonths($ymOf($on), -($n - $i));
        }

        return $months;
    };

    $gaugeMonths = $lastCompleteMonths($today, 6);
    $gaugeRows = [];
    foreach ($gaugeMonths as $ym) {
        $categories = [];
        $spend = 0;
        foreach ($p['essential_categories'] as $c) {
            $categories[$c] = $categoryOut($ym, $c);
            $spend += $categories[$c];
        }
        // Plus the confirmed recurring transfers into loan accounts (the car payment), dated by the loan's side.
        $loans = 0;
        $loanRows = [];
        foreach ($ledger as $t) {
            if ($ymOf($t['date']) !== $ym || $t['transfer'] === null || ($acc[$t['account']]['kind'] ?? null) !== 'loan' || $t['amount'] <= 0) {
                continue;
            }
            $payer = null;
            foreach ($ledger as $u) {
                if ($u['account'] === $t['transfer'] && $u['transfer'] === $t['account'] && $u['amount'] === -$t['amount'] && abs($dayNumber($u['date']) - $dayNumber($t['date'])) <= 5) {
                    $payer = $u;
                    break;
                }
            }
            if ($payer !== null && $paidRecurring($payer) !== null) {
                $loans += $t['amount'];
                $loanRows[] = ['date' => $t['date'], 'amount' => $t['amount'], 'item' => $paidRecurring($payer)];
            }
        }
        foreach ($p['essential_categories'] as $c) {
            $want = $yearExpected['actuals'][$ym]['out'][$c] ?? 0;
            $checks[] = ['what' => "essential {$ym} {$c}", 'ok' => $categories[$c] === $want, 'got' => $categories[$c], 'want' => $want];
        }
        $gaugeRows[] = ['month' => $ym, 'categories' => $categories, 'categories_total' => $spend, 'loan_transfers' => $loans, 'loan_rows' => $loanRows, 'essential' => $spend + $loans];
    }
    $gaugeSum = array_sum(array_column($gaugeRows, 'essential'));
    $gaugeAverage = $halfUp($gaugeSum, 6);
    $emergencyMoney = $balance('emg', $today);
    $tenths = static fn (int $money, int $monthly): int => $money <= 0 ? 0 : intdiv($money * 10, $monthly); // R4
    $showTenths = static fn (int $t): string => intdiv($t, 10).'.'.($t % 10);
    $emergencyGoal = array_values(array_filter($p['goals'], static fn (array $g): bool => $g['is_emergency'] ?? false))[0];
    $typed = $p['gauge_typed_figure'];
    // The budget as the source (X4's option): October's budget amounts in the essential
    // categories, plus the loan payment item's amount (the car payment).
    $budgetOctober = $yearExpected['budget']['2026-10']['categories'];
    $budgetCategories = [];
    foreach ($p['essential_categories'] as $c) {
        $budgetCategories[$c] = isset($budgetOctober[$c]) ? $budgetOctober[$c]['budgeted'] : 0;
    }
    $carItem = array_values(array_filter($active, static fn (array $r): bool => ($r['transfer_to'] ?? null) === 'car'))[0];
    $budgetMonthly = array_sum($budgetCategories) - $carItem['amount'];

    $gauge = [
        'months' => $gaugeMonths, 'rows' => $gaugeRows, 'sum' => $gaugeSum, 'average' => $gaugeAverage,
        'emergency_money' => $emergencyMoney, 'months_covered_tenths' => $tenths($emergencyMoney, $gaugeAverage), 'months_covered' => $showTenths($tenths($emergencyMoney, $gaugeAverage)),
        'target_months' => $emergencyGoal['target_months'], 'target_amount' => $gaugeAverage * $emergencyGoal['target_months'],
        'short_of_target' => $gaugeAverage * $emergencyGoal['target_months'] - $emergencyMoney,
        'typed' => ['monthly' => $typed, 'tenths' => $tenths($emergencyMoney, $typed), 'months' => $showTenths($tenths($emergencyMoney, $typed))],
        'from_budget' => ['categories' => $budgetCategories, 'loan' => -$carItem['amount'], 'monthly' => $budgetMonthly, 'tenths' => $tenths($emergencyMoney, $budgetMonthly), 'months' => $showTenths($tenths($emergencyMoney, $budgetMonthly))],
        'gauge_scale_months' => 6,
    ];

    $goalFigures = static function (array $g, string $on, bool $withM13 = false) use ($goalSaved, $gaugeAverage, $monthsLeft, $ceilDiv, $halfUp, $lastCompleteMonths, $monthEnd, $addMonths, $ymOf): array {
        $saved = $goalSaved($g, $on, $withM13);
        $target = $g['target'] ?? null;
        if ($g['is_emergency'] ?? false) {
            $target = $gaugeAverage * $g['target_months'];
        }
        $left = max(0, $target - $saved);
        $percent = $saved <= 0 ? 0 : intdiv($saved * 100, $target); // R4
        $out = ['key' => $g['key'], 'name' => $g['name'], 'money' => $g['money'], 'account' => $g['account'], 'saved' => $saved, 'target' => $target, 'left' => $left, 'percent' => min(100, $percent), 'reached_offered' => $saved >= $target];
        if (($g['target_date'] ?? null) !== null) {
            $months = $monthsLeft($on, $g['target_date']);
            $out['target_date'] = $g['target_date'];
            if ($months === null) {
                $out['date_passed'] = true;
                $out['still_to_save'] = $left;
            } else {
                $out['months_left'] = $months;
                $out['needed'] = $ceilDiv($left, $months);
                $out['needed_exact'] = "{$left} / {$months}";
            }
        }
        $last = $lastCompleteMonths($on, 3);
        $before = $goalSaved($g, $monthEnd($addMonths($last[0], -1)), $withM13);
        $after = $goalSaved($g, $monthEnd($last[2]), $withM13);
        $pace = $halfUp($after - $before, 3);
        $out['pace'] = ['months' => $last, 'from' => $before, 'to' => $after, 'change' => $after - $before, 'per_month' => $pace];
        if ($pace > 0 && $left > 0) {
            $out['pace']['about_months'] = $ceilDiv($left, $pace);
        } elseif ($pace <= 0) {
            $out['pace']['none'] = true;
        }
        $series = [];
        for ($ym = $ymOf($g['starts_on']); $monthEnd($ym) < $on; $ym = $addMonths($ym, 1)) {
            $series[] = ['date' => $monthEnd($ym), 'saved' => $goalSaved($g, $monthEnd($ym), $withM13)];
        }
        $series[] = ['date' => $on, 'saved' => $saved, 'today' => true];
        $out['series'] = $series;
        $out['entries'] = array_merge($g['entries'], $withM13 ? ($g['thirteenth_month_entries'] ?? []) : []);

        return $out;
    };
    $goalByKey = static fn (string $key): array => array_values(array_filter($p['goals'], static fn (array $g): bool => $g['key'] === $key))[0];
    $goals = array_map(static fn (array $g): array => $goalFigures($g, $today), $p['goals']);
    $tripReached = $goalFigures($goalByKey('trip'), '2026-11-04', true);

    // Over-earmarking on Joint Savings: every day of the year, and each month end.
    $earmarkGoals = array_values(array_filter($p['goals'], static fn (array $g): bool => $g['money'] === 'earmark'));
    $earmarks = static function (string $date) use ($earmarkGoals, $goalSaved): int {
        $s = 0;
        foreach ($earmarkGoals as $g) {
            $s += $goalSaved($g, $date);
        }

        return $s;
    };
    $overDays = [];
    for ($d = '2026-01-01'; $d <= $today; $d = $addDays($d, 1)) {
        $b = $balance('sav', $d);
        $marks = $earmarks($d);
        if ($marks > $b) {
            $overDays[] = ['date' => $d, 'balance' => $b, 'earmarks' => $marks, 'short' => $marks - $b];
        }
    }
    $monthEnds = [];
    for ($ym = '2026-01'; $ym <= '2026-09'; $ym = $addMonths($ym, 1)) {
        $d = $monthEnd($ym);
        $b = $balance('sav', $d);
        $per = [];
        foreach ($earmarkGoals as $g) {
            $per[$g['key']] = $goalSaved($g, $d);
        }
        $marks = $earmarks($d);
        $monthEnds[] = ['date' => $d, 'balance' => $b, 'earmarks' => $marks, 'per' => $per, 'over' => $marks > $b ? $marks - $b : 0];
    }
    $over = ['account' => 'sav', 'month_ends' => $monthEnds, 'days' => $overDays, 'today' => ['balance' => $balance('sav', $today), 'earmarks' => $earmarks($today), 'free' => $balance('sav', $today) - $earmarks($today)]];

    // =========================================================================
    // C. CASH FLOW (X5 to X9)
    // =========================================================================
    $cf = $p['cash_flow'];
    $included = $cf['included'];
    $occurrences = static function (array $item, string $from, string $to) use ($nextDate): array {
        $out = [];
        if (($item['next'] ?? null) === null) {
            return $out;
        }
        for ($d = $item['next']; $d <= $to; $d = $nextDate($item, $d)) {
            if ($d >= $from) {
                $out[] = $d;
            }
        }

        return $out;
    };
    $everydayTotal = static function (string $account) use (&$ledger, $today, $addDays, $cf, $paidRecurring): array {
        $end = $addDays($today, -1);
        $start = $addDays($end, -($cf['everyday_days'] - 1));
        $total = 0;
        $count = 0;
        $excluded = 0;
        $refunds = 0;
        foreach ($ledger as $t) {
            if ($t['account'] !== $account || $t['date'] < $start || $t['date'] > $end || $t['transfer'] !== null) {
                continue;
            }
            if ($t['amount'] >= 0) {
                if (! str_contains((string) $t['category'], 'Income')) {
                    $refunds += $t['amount'];
                }

                continue;
            }
            if ($paidRecurring($t) !== null) {
                $excluded += $t['amount'];

                continue;
            }
            $total += $t['amount'];
            $count++;
        }

        return ['start' => $start, 'end' => $end, 'days' => $cf['everyday_days'], 'total' => $total, 'count' => $count, 'excluded_recurring' => $excluded, 'refunds_not_counted' => $refunds];
    };
    $projection = static function (int $horizon, bool $everyday = true, ?array $cushions = null, ?array $warnOn = null) use ($cf, $included, $today, $addDays, $balance, $active, $dayNumber, $nextDate, $occurrences, $everydayTotal, $halfUp, $acc): array {
        $cushions ??= $cf['cushions'];
        $warnOn ??= $cf['warning_on'];
        $last = $addDays($today, $horizon);
        $accounts = [];
        foreach ($included as $account) {
            $start = $balance($account, $today);
            $events = [];
            // Overdue: an expected date up to today, not paid, from the last 45 days: assumed tomorrow.
            $overdueListed = [];
            foreach ($active as $item) {
                if ($item['account'] !== $account || ($item['next'] ?? null) === null || $item['next'] > $today) {
                    continue;
                }
                if ($dayNumber($today) - $dayNumber($item['next']) <= $cf['overdue_window_days']) {
                    $events[] = ['date' => $addDays($today, 1), 'name' => $item['name'], 'amount' => $item['amount'], 'kind' => 'overdue', 'since' => $item['next'], 'transfer' => ($item['transfer_to'] ?? null) !== null];
                } else {
                    $overdueListed[] = ['name' => $item['name'], 'since' => $item['next']];
                }
            }
            foreach ($active as $item) {
                if ($item['account'] !== $account) {
                    continue;
                }
                if (($item['transfer_to'] ?? null) !== null && in_array($item['transfer_to'], $included, true)) {
                    continue; // nets to zero (none in the fixture)
                }
                $first = $item['next'];
                if ($first !== null && $first <= $today) {
                    $first = $nextDate($item, $first); // the overdue one is counted above
                }
                $ends = $cf['ends_on'][$item['name']] ?? null;
                foreach ($occurrences(['next' => $first] + $item, $addDays($today, 1), $last) as $d) {
                    if ($ends !== null && $d > $ends) {
                        continue;
                    }
                    foreach ($cf['skipped'] as $s) {
                        if ($s['item'] === $item['name'] && $s['date'] === $d) {
                            continue 2;
                        }
                    }
                    $events[] = ['date' => $d, 'name' => $item['name'], 'amount' => $item['amount'], 'kind' => ($item['transfer_to'] ?? null) !== null ? 'transfer' : $item['kind'], 'about' => $item['about'], 'transfer' => ($item['transfer_to'] ?? null) !== null];
                }
            }
            foreach ($cf['one_time'] as $o) {
                if ($o['account'] === $account && $o['date'] > $today && $o['date'] <= $last) {
                    $events[] = ['date' => $o['date'], 'name' => $o['name'], 'amount' => $o['amount'], 'kind' => 'one-time'];
                }
            }
            usort($events, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
            $ev = $everyday ? $everydayTotal($account) : null;
            $days = [];
            $bal = $start;
            $previous = 0;
            $cushion = $cushions[$account] ?? 0;
            $low = null;
            $warning = null;
            // Approved November 18: a cash account is left out of the warning unless switched on.
            $warns = $acc[$account]['kind'] !== 'cash' || in_array($account, $warnOn, true);
            for ($d = 1; $d <= $horizon; $d++) {
                $date = $addDays($today, $d);
                $todays = array_values(array_filter($events, static fn (array $x): bool => $x['date'] === $date));
                $everydayAmount = 0;
                if ($ev !== null) {
                    $through = $halfUp($ev['total'] * $d, $cf['everyday_days']);
                    $everydayAmount = $through - $previous;
                    $previous = $through;
                }
                $bal += array_sum(array_column($todays, 'amount')) + $everydayAmount;
                $days[] = ['day' => $d, 'date' => $date, 'events' => array_map(static fn (array $x): array => ['name' => $x['name'], 'amount' => $x['amount'], 'kind' => $x['kind'], 'since' => $x['since'] ?? null, 'about' => (bool) ($x['about'] ?? false)], $todays), 'everyday' => $everydayAmount, 'end' => $bal];
                if ($low === null || $bal < $low['balance']) {
                    $low = ['date' => $date, 'balance' => $bal];
                }
                if ($warning === null && $warns && $bal < $cushion) {
                    $outs = array_values(array_filter($todays, static fn (array $x): bool => $x['amount'] < 0));
                    usort($outs, static fn (array $a, array $b): int => $a['amount'] <=> $b['amount']);
                    $warning = ['date' => $date, 'balance' => $bal, 'cushion' => $cushion, 'cause' => $outs !== [] ? $outs[0]['name'] : 'everyday spending', 'below' => $cushion - $bal];
                }
            }
            $accounts[$account] = [
                'start' => $start, 'cushion' => $cushion, 'warns' => $warns,
                'everyday' => $ev === null ? null : [...$ev, 'per_day_exact' => "{$ev['total']} / 90"],
                'days' => $days, 'low' => $low, 'warning' => $warning, 'overdue_listed' => $overdueListed,
                'events_total' => array_sum(array_column($events, 'amount')),
            ];
        }
        $all = [];
        for ($d = 0; $d < $horizon; $d++) {
            $sum = 0;
            foreach ($included as $a) {
                $sum += $accounts[$a]['days'][$d]['end'];
            }
            $all[] = ['date' => $accounts[$included[0]]['days'][$d]['date'], 'end' => $sum];
        }
        $allLow = null;
        foreach ($all as $x) {
            if ($allLow === null || $x['end'] < $allLow['balance']) {
                $allLow = ['date' => $x['date'], 'balance' => $x['end']];
            }
        }

        return ['horizon' => $horizon, 'from' => $addDays($today, 1), 'to' => $last, 'everyday' => $everyday, 'accounts' => $accounts, 'all' => ['start' => array_sum(array_map(static fn (string $a): int => $accounts[$a]['start'], $included)), 'days' => $all, 'low' => $allLow]];
    };
    $withoutPaymentItem = static function (string $kind) use ($acc, $active, $balance, $today): array {
        $out = [];
        foreach ($acc as $a) {
            if ($a['kind'] !== $kind || $balance($a['key'], $today) >= 0) {
                continue;
            }
            foreach ($active as $r) {
                if (($r['transfer_to'] ?? null) === $a['key']) {
                    continue 2;
                }
            }
            $out[] = ['key' => $a['key'], 'name' => $a['name'], 'balance' => $balance($a['key'], $today)];
        }

        return $out;
    };
    $notInProjection = (static function () use (&$ledger, $today, $addDays, $included, $paidRecurring): array {
        $end = $addDays($today, -1);
        $start = $addDays($end, -89);
        $rows = [];
        foreach ($ledger as $t) {
            if (in_array($t['account'], $included, true) && $t['transfer'] !== null && ! in_array($t['transfer'], $included, true) && $t['amount'] < 0 && $t['date'] >= $start && $t['date'] <= $end && $paidRecurring($t) === null) {
                $rows[] = ['date' => $t['date'], 'account' => $t['account'], 'to' => $t['transfer'], 'amount' => $t['amount']];
            }
        }

        return ['start' => $start, 'end' => $end, 'count' => count($rows), 'total' => array_sum(array_column($rows, 'amount')), 'rows' => $rows];
    })();
    $cashflow = [
        'd30' => $projection(30), 'd60' => $projection(60), 'd90' => $projection(90),
        'd30_no_everyday' => $projection(30, false),
        'd30_no_cushion' => $projection(30, true, ['chk' => 0, 'cash' => 0]),
        'd30_cash_warning_off' => $projection(30, true, null, []),
        'cards_without_payment_item' => $withoutPaymentItem('credit'),
        'loans_without_payment_item' => $withoutPaymentItem('loan'),
        'not_in_projection' => $notInProjection,
    ];

    // =========================================================================
    // D. THE DEBT PLANNER (X10 to X12)
    // =========================================================================
    $terms = $p['debt_terms'];
    $interestFor = static function (array $t, int $owed, string $ym) use ($monthEnd, $daysIn): array {
        if ($t['method'] === 'none') {
            return ['interest' => 0, 'apr' => 0, 'promo' => false, 'exact' => '0'];
        }
        $promo = $t['promo_until'] !== null && $monthEnd($ym) <= $t['promo_until'];
        $apr = $promo ? $t['promo_apr_milli'] : $t['apr_milli'];
        if ($apr === 0) {
            return ['interest' => 0, 'apr' => $apr, 'promo' => $promo, 'exact' => '0'];
        }
        if ($t['method'] === 'monthly') {
            return ['interest' => intdiv(2 * $owed * $apr + 1200000, 2 * 1200000), 'apr' => $apr, 'promo' => $promo, 'exact' => "{$owed} x {$apr} / 1,200,000"];
        }
        $days = $daysIn((int) substr($ym, 0, 4), (int) substr($ym, 5, 2));

        return ['interest' => intdiv(2 * $owed * $apr * $days + 36500000, 2 * 36500000), 'apr' => $apr, 'promo' => $promo, 'exact' => "{$owed} x {$apr} x {$days} / 36,500,000"];
    };
    $minimumFor = static function (array $min, int $after, int $interest) use ($halfUp): int {
        if ($min['rule'] === 'fixed') {
            $m = $min['amount'];
        } else {
            $m = $halfUp($after * $min['percent_milli'], 100000);
            if ($min['rule'] === 'percent_plus_interest') {
                $m += $interest;
            }
            $m = max($m, $min['floor']);
        }

        return min($m, $after);
    };
    $order = static function (array $keys, array $starts, string $kind) use ($terms, $acc): array {
        $list = $keys;
        usort($list, static function (string $a, string $b) use ($starts, $kind, $terms, $acc): int {
            $byBalance = $starts[$a] <=> $starts[$b];
            $byRate = $terms[$b]['apr_milli'] <=> $terms[$a]['apr_milli'];
            $byName = strcmp($acc[$a]['name'], $acc[$b]['name']);

            return $kind === 'snowball' ? ($byBalance ?: $byRate ?: $byName) : ($byRate ?: $byBalance ?: $byName);
        });

        return $list;
    };
    $schedule = static function (string $start, array $keys, string $kind, ?array $custom = null, int $extra = 0, bool $minimumsOnly = false, bool $freedStay = true, array $termsOverride = [], array $startsOverride = []) use ($balance, $terms, $order, $addMonths, $ymOf, $interestFor, $minimumFor): array {
        $starts = [];
        foreach ($keys as $k) {
            $starts[$k] = $startsOverride[$k] ?? -$balance($k, $start);
        }
        $termsOf = static fn (string $k): array => [...$terms[$k], ...($termsOverride[$k] ?? [])];
        $seq = $kind === 'custom' ? array_values(array_filter($custom, static fn (string $k): bool => in_array($k, $keys, true))) : $order($keys, $starts, $kind === 'minimums' ? 'snowball' : $kind);
        $bal = $starts;
        $month1 = $addMonths($ymOf($start), 1);
        $months = [];
        $overMonths = [];
        $budget = null;
        $stop = null;
        $totalInterest = 0;
        $totalPaid = 0;
        $notFalling = 0;
        $payoff = [];
        for ($i = 0; $i < 600; $i++) {
            $ym = $addMonths($month1, $i);
            $rows = [];
            $before = array_sum($bal);
            // 1. Interest on the balance carried in.
            foreach ($seq as $k) {
                if ($bal[$k] <= 0) {
                    continue;
                }
                $it = $interestFor($termsOf($k), $bal[$k], $ym);
                $rows[$k] = ['carried_in' => $bal[$k], 'interest' => $it['interest'], 'apr' => $it['apr'], 'promo' => $it['promo'], 'exact' => $it['exact'], 'minimum' => 0, 'payment' => 0];
                $bal[$k] += $it['interest'];
                $totalInterest += $it['interest'];
            }
            // 2. Minimums on the balance after interest.
            $minimums = 0;
            foreach ($seq as $k) {
                if (isset($rows[$k])) {
                    $rows[$k]['minimum'] = $minimumFor($termsOf($k)['minimum'], $bal[$k], $rows[$k]['interest']);
                    $minimums += $rows[$k]['minimum'];
                }
            }
            if ($i === 0) {
                $budget = $minimums + $extra; // never below month 1's minimums
            }
            $available = $minimumsOnly ? $minimums : ($freedStay ? $budget : $minimums + $extra);
            // A later month whose minimums are above the fixed amount pays them anyway, marked.
            $overBy = ! $minimumsOnly && $available < $minimums ? $minimums - $available : 0;
            if ($overBy > 0) {
                $overMonths[] = ['month' => $ym, 'budget' => $available, 'minimums' => $minimums, 'over_by' => $overBy];
                $available = $minimums;
            }
            foreach ($seq as $k) {
                if (isset($rows[$k])) {
                    $rows[$k]['payment'] = $rows[$k]['minimum'];
                    $bal[$k] -= $rows[$k]['minimum'];
                    $available -= $rows[$k]['minimum'];
                }
            }
            // 3. The rest, in order, up to each balance, in the same month.
            if (! $minimumsOnly) {
                foreach ($seq as $k) {
                    if (! isset($rows[$k]) || $available <= 0 || $bal[$k] <= 0) {
                        continue;
                    }
                    $pay = min($available, $bal[$k]);
                    $rows[$k]['payment'] += $pay;
                    $bal[$k] -= $pay;
                    $available -= $pay;
                }
            }
            $debts = [];
            foreach ($seq as $k) {
                if (isset($rows[$k])) {
                    $rows[$k]['after'] = $bal[$k];
                    $totalPaid += $rows[$k]['payment'];
                    if ($bal[$k] === 0 && ! isset($payoff[$k])) {
                        $payoff[$k] = $ym;
                    }
                    $debts[$k] = $rows[$k];
                }
            }
            $months[] = ['month' => $ym, 'debts' => $debts, 'interest' => array_sum(array_column($debts, 'interest')), 'payment' => array_sum(array_column($debts, 'payment')), 'owed_after' => array_sum($bal), 'budget' => $minimumsOnly ? $minimums : $budget, 'minimums' => $minimums, 'unspent' => $available, 'over_by' => $overBy];
            $after = array_sum($bal);
            if ($after === 0) {
                break;
            }
            $notFalling = $after >= $before ? $notFalling + 1 : 0;
            if ($notFalling >= 12) {
                $stop = ['kind' => 'never', 'month' => $ym, 'reason' => 'total owed has not fallen for 12 months running'];
                break;
            }
            if ($i === 599) {
                $stop = ['kind' => 'never', 'month' => $ym, 'reason' => '600 months'];
            }
        }
        $done = $stop === null ? $months[count($months) - 1]['month'] : null;

        return [
            'start' => $start, 'order' => $seq, 'kind' => $kind, 'extra' => $extra, 'budget' => $budget, 'starts' => $starts,
            'months' => $months, 'stop' => $stop, 'over_months' => $overMonths, 'months_to_debt_free' => $done !== null ? count($months) : null,
            'debt_free_month' => $done, 'total_interest' => $totalInterest, 'total_paid' => $totalPaid, 'payoff' => $payoff,
        ];
    };
    $dp = $p['debt_plans'];
    $all5 = ['visa', 'mc', 'car', 'rosa', 'store'];
    $schedules = [
        'snowball' => $schedule($dp['start'], $all5, 'snowball', null, $dp['extra']),
        'avalanche' => $schedule($dp['start'], $all5, 'avalanche', null, $dp['extra']),
        'custom' => $schedule($dp['start'], $all5, 'custom', $dp['custom_order'], $dp['extra']),
        'minimums' => $schedule($dp['start'], $all5, 'minimums', null, 0, true),
    ];
    $alternatives = [
        'snowball_total_falls' => $schedule($dp['start'], $all5, 'snowball', null, $dp['extra'], false, false),
        'never' => $schedule($dp['start'], $dp['never_ends_demo']['debts'], 'snowball', null, 0, false, true, ['visa' => ['minimum' => $dp['never_ends_demo']['override_minimum']]]),
        'minimums_over' => $schedule($dp['start'], $dp['minimums_over_demo']['debts'], 'snowball', null, $dp['minimums_over_demo']['extra'], false, true, [], $dp['minimums_over_demo']['starts']),
    ];

    // =========================================================================
    // E. TRACKING (X13): the plan started September 30, months October and November 2026
    // =========================================================================
    $tp = $p['tracked_plan'];
    $tracked = $schedule($tp['start'], $tp['debts'], $tp['order'], null, $tp['extra']);
    // The statement-balance helper: one transaction for the difference, on the date typed.
    $sb = $p['thirteenth_month']['statement_balance'];
    $keepBefore = $balance($sb['account'], $sb['date'], true);
    $difference = $sb['lender_balance'] - $keepBefore;
    $m13[] = ['date' => $sb['date'], 'account' => $sb['account'], 'payee' => 'Update to the statement\'s balance', 'amount' => $difference, 'category' => $sb['category'], 'transfer' => null, 'split' => null, 'typed_by_you' => true];
    $statement = ['account' => $sb['account'], 'date' => $sb['date'], 'keep_before' => $keepBefore, 'lender' => $sb['lender_balance'], 'difference' => $difference];
    $all13 = array_merge($ledger, $m13);
    $tracking = [];
    foreach (['2026-10', '2026-11'] as $ym) {
        $planned = array_values(array_filter($tracked['months'], static fn (array $m): bool => $m['month'] === $ym))[0];
        foreach ($tp['debts'] as $k) {
            $in = array_values(array_filter($all13, static fn (array $t): bool => $t['account'] === $k && $ymOf($t['date']) === $ym));
            $pays = array_values(array_filter($in, static fn (array $t): bool => $t['transfer'] !== null && $t['amount'] > 0));
            $credits = array_values(array_filter($in, static fn (array $t): bool => $t['transfer'] === null && $t['amount'] > 0 && $t['category'] === null));
            $spend = array_values(array_filter($in, static fn (array $t): bool => $t['transfer'] === null && $t['amount'] < 0 && $t['category'] !== 'Bills › Interest and fees'));
            $fees = array_values(array_filter($in, static fn (array $t): bool => $t['category'] === 'Bills › Interest and fees'));
            $actualPayment = array_sum(array_column($pays, 'amount'));
            $owed = -$balance($k, $monthEnd($ym), true); // the thirteenth month already holds the helper's row
            $row = $planned['debts'][$k] ?? ['payment' => 0, 'after' => 0, 'minimum' => 0];
            $diff = $row['after'] - $owed; // plus: less is owed than planned (ahead)
            $tracking[] = [
                'month' => $ym, 'debt' => $k, 'paid_against_planned' => $actualPayment - $row['payment'], 'planned_payment' => $row['payment'], 'planned_minimum' => $row['minimum'],
                'actual_payment' => $actualPayment, 'planned_balance' => $row['after'], 'actual_balance' => $owed, 'ahead_by' => max(0, $diff), 'behind_by' => max(0, -$diff),
                'new_spending' => -array_sum(array_column($spend, 'amount')),
                'credits_not_counted' => array_map(static fn (array $t): array => ['date' => $t['date'], 'amount' => $t['amount'], 'payee' => $t['payee']], $credits),
                'interest_rows' => -array_sum(array_column($fees, 'amount')),
                'payments' => array_map(static fn (array $t): array => ['date' => $t['date'], 'amount' => $t['amount']], $pays),
            ];
        }
    }

    $balancesToday = [];
    foreach (array_keys($acc) as $k) {
        $balancesToday[$k] = $balance($k, $today);
    }

    return [
        'about' => 'Worked out by tests/Support/HouseholdPlan/expectations.php from plan.json, ../HouseholdYear/year.json and ../HouseholdRows.php, without Keep\'s code. Cents; money out is minus in balances; debts are owed as plus in schedules; rates in thousandths of a percent.',
        'today' => $today,
        'accounts' => $acc,
        'balances_today' => $balancesToday,
        'gauge' => $gauge,
        'goals' => $goals,
        'goal_trip_reached' => $tripReached,
        'goal_car_jul31' => $goalFigures($goalByKey('car'), '2026-07-31'),
        'over' => $over,
        'cashflow' => $cashflow,
        'schedules' => $schedules,
        'alt' => $alternatives,
        'tracking' => ['plan' => $tracked, 'rows' => $tracking, 'statement' => $statement, 'm13' => $m13],
        'terms' => $terms,
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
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

return $plan;
