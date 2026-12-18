<?php

/*
 * The Moreno household's people and "whose", worked out by hand: Keep 0.7's
 * expected figures for the Whose choice on Accounts, Home, Spending and
 * Reports (KEEP_0.7_PLAN.md, sections B and G, "Done when › Whose"; order
 * step 2). Decisions H2 to H8 were approved on December 18, 2026; the
 * people's names and the investment accounts' owners are proposals (see
 * people.json).
 *
 * Like the earlier expectations scripts, this one uses none of Keep's classes
 * and no framework. It reads people.json beside it and, for the household,
 * ../HouseholdYear/year.json and ../HouseholdRows.php (every row and transfer
 * from November 1, 2025 to October 24, 2026), ../HouseholdPlan/plan.json (0.4's
 * two debts, opened October 1, 2026 with no row), ../HouseholdInvest/invest.json
 * and the figures 0.5's script worked out (../HouseholdInvest/expected.json:
 * each investment account's cash rows and its value at each month end), and
 * ../HouseholdTax/tax.json (how 0.6 splits each 2026 paycheck). The other
 * fixtures' expected.json files are read only to cross-check the Everyone
 * figures, never to make a figure.
 *
 * Money is whole cents in PHP integers; nothing is rounded (every figure is a
 * sum of whole cents). Run it after changing people.json:
 *
 *     php tests/Support/HouseholdPeople/expectations.php          writes expected.json
 *     php tests/Support/HouseholdPeople/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules (the plan's section B, H6 and H7, as approved):
 *
 * - P1 Every account is Shared or one person's (people.json "whose"). The
 *   Whose choice is Everyone, Shared, or one person, meaning that person's own
 *   accounts only. A figure for a choice is the same figure worked out over
 *   that choice's accounts only, so Shared + each person = Everyone, to the
 *   cent, for every total. The script proves it for every figure it writes
 *   ("sums" and the checks).
 * - P2 Everyone can see every account in 0.7 (private accounts are 0.7.1), so
 *   Everyone's figures are the household's figures as 0.1 to 0.6 have them;
 *   the checks compare them with the earlier fixtures' expected figures.
 * - P3 A person turned off keeps their accounts: they count in Everyone and
 *   under their own name (Elena has none in this fixture).
 * - P4 Balances (Accounts, Home's tiles, Reports › Net worth) are each
 *   account's opening balance plus every row and transfer side dated on or
 *   before the day; an account opened later is not counted before it opens.
 *   Home's Cash is checking, savings and cash; Credit cards is the credit
 *   accounts; "own" and "owe" are the accounts above and below zero.
 * - P5 Money in and money out (Spending, Reports › Money in and out, Home's
 *   six months) are as 0.2 counts a month: each split line in its own
 *   category, a refund lowers its category, money with no category on its own
 *   line, and transfers never counted. With a Whose choice a transfer between
 *   a shared and a personal account still shows on both sides (H6) and is
 *   still not money in or out; each choice's transfers in and out are listed
 *   so its net worth's change adds up: change = in - out + transfers in -
 *   transfers out + opening balances of accounts opened that month.
 * - P6 The budget stays the household's (H6): its amounts are not split by
 *   Whose. Only actuals are: Home's "spent in budgeted categories" is the
 *   choice's money out in October in the categories October's budget has.
 * - P7 Investments (0.5): an investment account's value at a month end is
 *   0.5's (its cash plus its holdings at that day's price); the HSA's value
 *   replaces its ledger balance, as 0.5's net worth does. Dividends, fees and
 *   interest are money in or out of the account they land in; trade legs
 *   never are.
 * - P8 With 0.6's paycheck splits, each 2026 month's money in and money out
 *   both rise by everything taken from that month's gross pay, in the account
 *   the paycheck lands in.
 */

$people = (static function (): array {
    $here = __DIR__;
    $readJson = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $p = $readJson($here.'/people.json');
    $year = $readJson($here.'/../HouseholdYear/year.json');
    $october = require $here.'/../HouseholdRows.php';
    $plan04 = $readJson($here.'/../HouseholdPlan/plan.json');
    $invest = $readJson($here.'/../HouseholdInvest/invest.json');
    $investExpected = $readJson($here.'/../HouseholdInvest/expected.json');
    $tax = $readJson($here.'/../HouseholdTax/tax.json');
    // Read only for the cross-checks (P2).
    $yearExpected = $readJson($here.'/../HouseholdYear/expected.json');
    $planExpected = $readJson($here.'/../HouseholdPlan/expected.json');
    $statementsExpected = $readJson($here.'/../HouseholdStatements/expected.json');
    $taxExpected = $readJson($here.'/../HouseholdTax/expected.json');
    $today = $p['today'];

    $checks = [];
    $check = static function (string $what, bool $ok) use (&$checks): void {
        $checks[] = ['what' => $what, 'ok' => $ok];
    };

    // ---------- the people and the Whose choices ----------
    $personKeys = array_column($p['people'], 'key');
    $names = array_column($p['people'], 'name', 'key');
    $choices = array_merge(['everyone', 'shared'], $personKeys);
    $parts = array_merge(['shared'], $personKeys);
    $check('exactly one owner, and it is the first person', array_column($p['people'], 'role') !== [] && $p['people'][0]['role'] === 'owner' && count(array_filter($p['people'], static fn (array $x): bool => $x['role'] === 'owner')) === 1);
    $check('every role is owner, member or viewer', array_diff(array_column($p['people'], 'role'), ['owner', 'member', 'viewer']) === []);
    $check('the owner is active', $p['people'][0]['active'] === true);
    $check('one member, one active viewer, one viewer turned off', array_map(static fn (array $x): string => $x['role'].($x['active'] ? '' : ' (off)'), array_slice($p['people'], 1)) === ['member', 'viewer', 'viewer (off)']);
    $check('people keys and sign-in names are unique', count(array_unique($personKeys)) === count($personKeys) && count(array_unique(array_column($p['people'], 'sign_in'))) === count($personKeys));

    // ---------- every account and whose it is ----------
    $accounts = []; // key => name, kind, opened (null: from the start), opening
    foreach ($october['accounts'] as $a) {
        $accounts[$a['key']] = ['name' => $a['name'], 'kind' => $a['kind'], 'opened' => null, 'opening' => $year['opening'][$a['key']], 'archived' => null];
    }
    foreach ($october['archived'] as $a) {
        $accounts[$a['key']] = ['name' => $a['name'], 'kind' => $a['kind'], 'opened' => null, 'opening' => 0, 'archived' => $a['archived']];
    }
    foreach ($plan04['new_accounts'] as $a) {
        $accounts[$a['key']] = ['name' => $a['name'], 'kind' => $a['kind'], 'opened' => $a['opened'], 'opening' => $a['opening'], 'archived' => null];
    }
    $investAccounts = [];
    foreach ($invest['new_accounts'] as $a) {
        $investAccounts[$a['key']] = ['name' => $a['name'], 'kind' => $a['kind']];
    }
    $whose = $p['whose']['accounts'];
    $investWhose = $p['whose']['investment_accounts'];
    $check('every account of the 0.1 to 0.4 household has a Whose, and nothing else does', count(array_diff(array_keys($accounts), array_keys($whose))) === 0 && count(array_diff(array_keys($whose), array_keys($accounts))) === 0);
    $check('every 0.5 investment account has a Whose, and nothing else does', count(array_diff(array_keys($investAccounts), array_keys($investWhose))) === 0 && count(array_diff(array_keys($investWhose), array_keys($investAccounts))) === 0);
    foreach (array_merge($whose, $investWhose) as $key => $w) {
        $check('the Whose of '.$key.' is Shared or a person', $w === null || in_array($w, $personKeys, true));
    }
    // Section G, word for word: the HSA and the Mastercard are Dana's, Wallet cash and the loan Luis's, the rest Shared.
    $check('the plan\'s own Whose for the ten accounts and the two archived ones', array_filter($whose) === ['mc' => 'dana', 'cash' => 'luis', 'hsa' => 'dana', 'rosa' => 'luis']);
    $part = static fn (?string $w): string => $w ?? 'shared';
    $inChoice = static fn (string $choice, ?string $w): bool => $choice === 'everyone' || $choice === ($w ?? 'shared');

    // ---------- every row and both sides of every transfer ----------
    $ledger = [];
    $add = static function (array $t) use (&$ledger): void {
        $t['id'] = count($ledger) + 1;
        $ledger[] = $t;
    };
    foreach ($year['rows'] as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'amount' => $r['amount'], 'lines' => isset($r['split']) ? array_map(static fn (array $l): array => [$l[0], $l[1]], $r['split']) : [[$r['category'], $r['amount']]], 'transfer' => null]);
    }
    foreach ($year['from_files'] as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'amount' => $r['amount'], 'lines' => [[$r['category'], $r['amount']]], 'transfer' => null]);
    }
    foreach ($year['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['account'], 'bank' => $t['bank'], 'amount' => $t['amount'], 'lines' => null, 'transfer' => $t['other']]);
        $add(['date' => $t['other_date'], 'account' => $t['other'], 'bank' => $t['other_bank'], 'amount' => -$t['amount'], 'lines' => null, 'transfer' => $t['account']]);
    }
    $octoberSplits = [];
    foreach ($year['october_splits'] as $s) {
        $octoberSplits[$s['date'].'|'.$s['account'].'|'.$s['bank'].'|'.$s['amount']] = $s['split'];
    }
    foreach ($october['rows'] as $r) {
        $split = $octoberSplits[$r['date'].'|'.$r['account'].'|'.$r['bank'].'|'.$r['amount']] ?? null;
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'amount' => $r['amount'], 'lines' => $split !== null ? array_map(static fn (array $l): array => [$l[0], $l[1]], $split) : [[$r['category'], $r['amount']]], 'transfer' => null]);
    }
    foreach ($october['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['from'], 'bank' => $t['from_bank'], 'amount' => -$t['amount'], 'lines' => null, 'transfer' => $t['to']]);
        $add(['date' => $t['to_date'], 'account' => $t['to'], 'bank' => $t['to_source'] === 'marked' ? null : $t['to_payee'], 'amount' => $t['amount'], 'lines' => null, 'transfer' => $t['from']]);
    }
    usort($ledger, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
    foreach ($ledger as $t) {
        if ($t['lines'] !== null && array_sum(array_column($t['lines'], 1)) !== $t['amount']) {
            throw new RuntimeException("The lines of {$t['date']} {$t['account']} {$t['amount']} do not add up.");
        }
    }
    $check('every row and transfer side is in a known account', array_diff(array_unique(array_column($ledger, 'account')), array_keys($accounts)) === []);
    $check('nothing is dated after today', max(array_column($ledger, 'date')) <= $today);
    $check('the two archived accounts and the two 0.4 debts have no row', array_intersect(array_unique(array_column($ledger, 'account')), ['old', 'fuelcard', 'rosa', 'store']) === []);

    // ---------- months and days ----------
    $months = [];
    for ($k = 0; $k < 12; $k++) {
        $months[] = (new DateTimeImmutable('2025-11-01', new DateTimeZone('UTC')))->modify('+'.$k.' months')->format('Y-m');
    }
    $monthEnd = static fn (string $month): string => (new DateTimeImmutable($month.'-01', new DateTimeZone('UTC')))->format('Y-m-t');
    // Reports › Net worth: each month's last day, and today for the month that is not over.
    $dayOf = static fn (string $month): string => min($monthEnd($month), $today);

    // ---------- balances (P4) ----------
    $isOpen = static fn (string $key, string $day): bool => $accounts[$key]['opened'] === null || $accounts[$key]['opened'] <= $day;
    $balanceOn = static function (string $key, string $day) use ($accounts, $ledger, $isOpen): ?int {
        if (! $isOpen($key, $day)) {
            return null;
        }
        $b = $accounts[$key]['opening'];
        foreach ($ledger as $t) {
            if ($t['account'] === $key && $t['date'] <= $day) {
                $b += $t['amount'];
            }
        }

        return $b;
    };
    $groupOf = static fn (string $kind): string => match ($kind) {
        'checking', 'savings', 'cash' => 'Checking, savings and cash',
        'credit' => 'Credit cards',
        'loan' => 'Loans',
        default => 'Other',
    };
    $balancesFor = static function (string $choice, string $day) use ($accounts, $whose, $balanceOn, $inChoice, $groupOf): array {
        $groups = ['Checking, savings and cash' => 0, 'Credit cards' => 0, 'Loans' => 0, 'Other' => 0];
        $own = 0;
        $owe = 0;
        $cardsOwed = 0;
        $count = 0;
        foreach ($accounts as $key => $a) {
            if (! $inChoice($choice, $whose[$key])) {
                continue;
            }
            $b = $balanceOn($key, $day);
            if ($b === null) {
                continue;
            }
            $count++;
            $groups[$groupOf($a['kind'])] += $b;
            $b >= 0 ? $own += $b : $owe -= $b;
            if ($a['kind'] === 'credit' && $b < 0) {
                $cardsOwed++;
            }
        }

        return ['accounts' => $count, 'groups' => $groups, 'own' => $own, 'owe' => $owe, 'net_worth' => $own - $owe, 'cards_owed' => $cardsOwed];
    };

    // Accounts: each account today, and each choice's total.
    $accountsToday = ['day' => $today, 'accounts' => [], 'by_whose' => []];
    foreach ($accounts as $key => $a) {
        $accountsToday['accounts'][$key] = ['name' => $a['name'], 'kind' => $a['kind'], 'archived' => $a['archived'], 'whose' => $whose[$key], 'balance' => $balanceOn($key, $today)];
    }
    foreach ($choices as $choice) {
        $b = $balancesFor($choice, $today);
        $accountsToday['by_whose'][$choice] = ['accounts' => $b['accounts'], 'total' => $b['net_worth'], 'groups' => $b['groups'], 'own' => $b['own'], 'owe' => $b['owe']];
    }

    // ---------- money in and money out, by month (P5) ----------
    $monthFor = static function (string $choice, string $month) use ($ledger, $whose, $inChoice): array {
        $out = [];
        $in = [];
        $needsIn = 0;
        $needsOut = 0;
        $transfersIn = 0;
        $transfersOut = 0;
        $rows = 0;
        foreach ($ledger as $t) {
            if (! str_starts_with($t['date'], $month) || ! $inChoice($choice, $whose[$t['account']])) {
                continue;
            }
            if ($t['transfer'] !== null) {
                $t['amount'] > 0 ? $transfersIn += $t['amount'] : $transfersOut -= $t['amount'];

                continue;
            }
            $rows++;
            foreach ($t['lines'] as [$category, $amount]) {
                if ($category === null) {
                    $amount > 0 ? $needsIn += $amount : $needsOut -= $amount;
                } elseif (str_starts_with($category, 'Income ›')) {
                    $in[$category] = ($in[$category] ?? 0) + $amount;
                } else {
                    $out[$category] = ($out[$category] ?? 0) - $amount;
                }
            }
        }
        ksort($out);
        ksort($in);
        $totalIn = array_sum($in) + $needsIn;
        $totalOut = array_sum($out) + $needsOut;

        return [
            'rows' => $rows,
            'in' => $totalIn,
            'out' => $totalOut,
            'net' => $totalIn - $totalOut,
            'needs_category_in' => $needsIn,
            'needs_category_out' => $needsOut,
            'in_by_category' => $in,
            'out_by_category' => $out,
            'transfers_in' => $transfersIn,
            'transfers_out' => $transfersOut,
        ];
    };
    $byMonth = [];
    foreach ($choices as $choice) {
        foreach ($months as $month) {
            $byMonth[$choice][$month] = $monthFor($choice, $month);
        }
    }

    // ---------- Reports › Net worth, by month end (P4, P5) ----------
    $netWorth = [];
    foreach ($choices as $choice) {
        $previous = $balancesFor($choice, '2025-10-31')['net_worth'];
        $netWorth[$choice]['2025-10'] = ['day' => '2025-10-31', 'net_worth' => $previous];
        foreach ($months as $month) {
            $day = $dayOf($month);
            $b = $balancesFor($choice, $day);
            $opened = 0;
            foreach ($accounts as $key => $a) {
                if ($a['opened'] !== null && str_starts_with($a['opened'], $month) && $inChoice($choice, $whose[$key])) {
                    $opened += $a['opening'];
                }
            }
            $m = $byMonth[$choice][$month];
            $change = $b['net_worth'] - $previous;
            $check('net worth of '.$choice.' in '.$month.': the change is in - out + transfers in - transfers out + opening balances', $change === $m['in'] - $m['out'] + $m['transfers_in'] - $m['transfers_out'] + $opened);
            $netWorth[$choice][$month] = ['day' => $day, 'groups' => $b['groups'], 'own' => $b['own'], 'owe' => $b['owe'], 'net_worth' => $b['net_worth'], 'change' => $change, 'opened' => $opened];
            $previous = $b['net_worth'];
        }
    }

    // ---------- Home, today (P4 to P6) ----------
    $budgeted = array_keys($yearExpected['budget']['2026-10']['categories']);
    $home = ['day' => $today, 'budgeted_categories_october' => $budgeted, 'by_whose' => []];
    foreach ($choices as $choice) {
        $b = $balancesFor($choice, $today);
        $oct = $byMonth[$choice]['2026-10'];
        $inBudgeted = 0;
        foreach ($budgeted as $category) {
            $inBudgeted += $oct['out_by_category'][$category] ?? 0;
        }
        $home['by_whose'][$choice] = [
            'cash' => $b['groups']['Checking, savings and cash'],
            'credit_cards' => $b['groups']['Credit cards'],
            'cards_owed' => $b['cards_owed'],
            'net_worth' => $b['net_worth'],
            'spent_all_october' => $oct['out'],
            'spent_in_budgeted_october' => $inBudgeted,
            'needs_category_out_october' => $oct['needs_category_out'],
            'six_months' => array_map(static fn (array $m): array => ['in' => $m['in'], 'out' => $m['out'], 'net' => $m['net']], array_slice($byMonth[$choice], 6, 6, true)),
        ];
    }

    // ---------- the 0.5 investments (P7) ----------
    $investMoney = [];
    foreach ($choices as $choice) {
        foreach ($months as $month) {
            $investMoney[$choice][$month] = ['in' => 0, 'out' => 0, 'in_by_category' => [], 'out_by_category' => []];
        }
    }
    foreach ($investExpected['cash'] as $acct => $rows) {
        $w = $acct === 'hsa' ? $whose['hsa'] : $investWhose[$acct];
        foreach ($rows as $r) {
            if ($r['trade_leg']) {
                continue;
            }
            $month = substr($r['date'], 0, 7);
            foreach ($choices as $choice) {
                if (! $inChoice($choice, $w)) {
                    continue;
                }
                $side = $r['amount'] > 0 ? 'in' : 'out';
                $amount = abs($r['amount']);
                $investMoney[$choice][$month][$side] += $amount;
                $investMoney[$choice][$month][$side.'_by_category'][$r['category']] = ($investMoney[$choice][$month][$side.'_by_category'][$r['category']] ?? 0) + $amount;
            }
        }
    }
    foreach ($months as $month) {
        $added = $investExpected['income_and_spending_by_month'][$month];
        $check('investment money in and out of '.$month.' equals 0.5\'s, by category', $investMoney['everyone'][$month]['in_by_category'] == $added['money_in_added'] && $investMoney['everyone'][$month]['out_by_category'] == $added['money_out_added']);
    }
    $investValues = [];
    foreach ($investExpected['month_ends'] as $end) {
        $day = $end['date'];
        foreach ($choices as $choice) {
            $base = $balancesFor($choice, $day)['net_worth'];
            $value = 0;
            foreach ($investWhose as $acct => $w) {
                if ($inChoice($choice, $w)) {
                    $value += $end['accounts'][$acct]['value'];
                }
            }
            // The HSA's value (its cash and, from October 5, its holdings) replaces its ledger balance.
            $hsa = $inChoice($choice, $whose['hsa']) ? $end['accounts']['hsa']['value'] - $balanceOn('hsa', $day) : 0;
            $investValues[$choice][$day] = ['investment_accounts' => $value, 'hsa_difference' => $hsa, 'net_worth_before' => $base, 'net_worth' => $base + $value + $hsa];
        }
        $check('net worth before investments on '.$day.' equals 0.5\'s', $investValues['everyone'][$day]['net_worth_before'] === $end['net_worth_before']);
        $check('net worth with investments on '.$day.' equals 0.5\'s', $investValues['everyone'][$day]['net_worth'] === $end['net_worth']);
    }

    // ---------- 0.6's paycheck splits (P8) ----------
    $deductions = [];
    foreach ($choices as $choice) {
        foreach ($months as $month) {
            if ($month >= '2026-01') {
                $deductions[$choice][$month] = 0;
            }
        }
    }
    foreach ($ledger as $t) {
        if ($t['transfer'] !== null || $t['date'] < '2026-01-01' || ! str_starts_with((string) $t['bank'], 'BRIGHTLINE LOGISTICS PAYROLL')) {
            continue;
        }
        $lines = $tax['paycheck_splits']['by_amount'][(string) $t['amount']] ?? throw new RuntimeException('No split for the paycheck of '.$t['date']);
        $taken = -array_sum(array_filter(array_column($lines, 1), static fn (int $a): bool => $a < 0));
        foreach ($choices as $choice) {
            if ($inChoice($choice, $whose[$t['account']])) {
                $deductions[$choice][substr($t['date'], 0, 7)] += $taken;
            }
        }
    }
    // 0.6's October also has the paycheck of October 29, after today: a row 0.6 adds, not counted here.
    $later = [];
    foreach ($tax['new_rows'] as $r) {
        if (str_starts_with($r['bank'], 'BRIGHTLINE LOGISTICS PAYROLL') && $r['date'] > $today) {
            $month = substr($r['date'], 0, 7);
            $later[$month] = ($later[$month] ?? 0) - array_sum(array_filter(array_column($tax['paycheck_splits']['by_amount'][(string) $r['amount']], 1), static fn (int $a): bool => $a < 0));
        }
    }
    foreach ($deductions['everyone'] as $month => $amount) {
        $check('the paycheck deductions of '.$month.' (to today) equal 0.6\'s', $amount + ($later[$month] ?? 0) === $taxExpected['spending_changes']['deductions_by_month'][$month]);
    }

    // ---------- Everyone is the household as the earlier fixtures have it (P2) ----------
    foreach ($yearExpected['balances'] as $day => $balances) {
        $mine = [];
        foreach (array_keys($balances) as $key) {
            $mine[$key] = $balanceOn($key, $day);
        }
        $check('balances on '.$day.' equal 0.2\'s', $mine === $balances);
    }
    $check('balances today equal 0.4\'s, its two debts included', array_map(static fn (array $a): ?int => $a['balance'], array_intersect_key($accountsToday['accounts'], $planExpected['balances_today'])) == $planExpected['balances_today']);
    foreach ($months as $month) {
        $a = $yearExpected['actuals'][$month];
        $m = $byMonth['everyone'][$month];
        $check('money in and out of '.$month.' equal 0.2\'s actuals', [$m['in'], $m['out'], $m['needs_category_in'], $m['needs_category_out']] === [$a['total_in'], $a['total_out'], $a['needs_category_in'], $a['needs_category_out']]);
        $check('money out by category of '.$month.' equals 0.2\'s', $m['out_by_category'] == $a['out'] && $m['in_by_category'] == $a['in']);
        $r = $statementsExpected['reports']['money_in_and_out']['months'][$month];
        $check('money in and out of '.$month.' equal 0.3\'s report', [$m['in'], $m['out'], $m['net']] === [$r['in'], $r['out'], $r['net']]);
        $n = $statementsExpected['net_worth'][$month];
        $eight = 0;
        foreach (array_keys($n['accounts']) as $key) {
            $eight += $balanceOn($key, $n['day']);
        }
        $check('net worth of '.$month.' over 0.3\'s eight accounts equals 0.3\'s', $eight === $n['net_worth']);
        $check('transfers in and out of '.$month.' cancel out for Everyone', $m['transfers_in'] === $m['transfers_out']);
    }
    $h = $yearExpected['home']['budget'];
    $check('Home\'s October money out equals 0.2\'s (all, and in budgeted categories)', [$home['by_whose']['everyone']['spent_all_october'], $home['by_whose']['everyone']['spent_in_budgeted_october']] === [$h['spent_all'], $h['spent_in_budgeted']]);
    $check('net worth today equals 0.5\'s net worth before investments', $accountsToday['by_whose']['everyone']['total'] === $investExpected['headline']['net_worth_before_investments_2026_10_31']);

    // ---------- Shared + each person = Everyone, for every figure (P1) ----------
    $leaves = static function (array $tree, string $prefix = '') use (&$leaves): array {
        $out = [];
        foreach ($tree as $k => $v) {
            $path = $prefix === '' ? (string) $k : $prefix.'.'.$k;
            if (is_array($v)) {
                $out += $leaves($v, $path);
            } elseif (is_int($v)) {
                $out[$path] = $v;
            }
        }

        return $out;
    };
    $adds = static function (string $figure, array $byChoice) use ($parts, $leaves, $check): void {
        $everyone = $leaves($byChoice['everyone']);
        $sum = [];
        foreach ($parts as $part) {
            foreach ($leaves($byChoice[$part]) as $path => $v) {
                $sum[$path] = ($sum[$path] ?? 0) + $v;
            }
        }
        $sum = array_filter($sum, static fn (int $v, string $path): bool => $v !== 0 || array_key_exists($path, $everyone), ARRAY_FILTER_USE_BOTH);
        ksort($sum);
        ksort($everyone);
        $check($figure.': Shared + each person = Everyone, in every one of its '.count($everyone).' figures', $sum === $everyone);
    };
    // Counts add up too (accounts, rows, cards owed); "day" and the category lists are not figures.
    $adds('Accounts today', $accountsToday['by_whose']);
    $adds('Home today', $home['by_whose']);
    $adds('Spending and Reports by month', $byMonth);
    $adds('Reports › Net worth', $netWorth);
    $adds('investment money in and out', $investMoney);
    $adds('net worth with investments', $investValues);
    $adds('0.6 paycheck deductions', $deductions);

    // The headline additions, written out (WORKED.md does them by hand).
    $sums = [];
    $line = static function (string $figure, callable $of) use ($choices, $parts, &$sums): void {
        $row = ['figure' => $figure];
        foreach ($choices as $choice) {
            $row[$choice] = $of($choice);
        }
        $row['parts_add_up'] = array_sum(array_map(static fn (string $x): int => $row[$x], $parts)) === $row['everyone'];
        $sums[] = $row;
    };
    $line('Accounts: total of every balance, '.$today, static fn (string $c): int => $accountsToday['by_whose'][$c]['total']);
    $line('Home: Cash, '.$today, static fn (string $c): int => $home['by_whose'][$c]['cash']);
    $line('Home: Credit cards, '.$today, static fn (string $c): int => $home['by_whose'][$c]['credit_cards']);
    $line('Home: spent in budgeted categories, October 2026', static fn (string $c): int => $home['by_whose'][$c]['spent_in_budgeted_october']);
    foreach ($months as $month) {
        $line('Spending: money in, '.$month, static fn (string $c): int => $byMonth[$c][$month]['in']);
        $line('Spending: money out, '.$month, static fn (string $c): int => $byMonth[$c][$month]['out']);
    }
    $line('Reports: money in, November 2025 to October 2026', static fn (string $c): int => array_sum(array_column($byMonth[$c], 'in')));
    $line('Reports: money out, November 2025 to October 2026', static fn (string $c): int => array_sum(array_column($byMonth[$c], 'out')));
    foreach ($months as $month) {
        $line('Reports: net worth, '.$netWorth['everyone'][$month]['day'], static fn (string $c): int => $netWorth[$c][$month]['net_worth']);
    }
    $line('Net worth with investments, 2026-10-31', static fn (string $c): int => $investValues[$c]['2026-10-31']['net_worth']);
    foreach ($sums as $row) {
        $check('written out: '.$row['figure'], $row['parts_add_up']);
    }

    $failed = array_values(array_map(static fn (array $c): string => $c['what'], array_filter($checks, static fn (array $c): bool => ! $c['ok'])));

    return [
        'about' => 'Worked out by tests/Support/HouseholdPeople/expectations.php from people.json and the earlier fixtures, without Keep\'s code. Cents; balances keep Keep\'s sign (a card owed is minus), money in and money out are positive amounts of what they name. A Whose choice is everyone, shared, or a person\'s key (that person\'s own accounts only).',
        'today' => $today,
        'people' => array_map(static fn (array $x): array => ['key' => $x['key'], 'name' => $x['name'], 'role' => $x['role'], 'active' => $x['active']], $p['people']),
        'choices' => array_merge(['everyone' => 'Everyone', 'shared' => 'Shared'], $names),
        'whose' => array_merge(
            array_map(static fn (array $a, string $key): array => ['key' => $key, 'name' => $a['name'], 'kind' => $a['kind'], 'whose' => $whose[$key], 'investment' => false], $accounts, array_keys($accounts)),
            array_map(static fn (array $a, string $key): array => ['key' => $key, 'name' => $a['name'], 'kind' => $a['kind'], 'whose' => $investWhose[$key], 'investment' => true], $investAccounts, array_keys($investAccounts)),
        ),
        'accounts_today' => $accountsToday,
        'home' => $home,
        'months' => ['range' => ['from' => $months[0], 'to' => end($months)], 'by_whose' => $byMonth],
        'net_worth' => ['by_whose' => $netWorth],
        'investments' => [
            'about' => '0.5\'s tests only: the investment accounts\' value at each 0.5 month end (October 2026 at October 31; 0.5 has no value for October 24), and the dividends, fees and interest they add to Spending.',
            'value' => ['by_whose' => $investValues],
            'money' => ['by_whose' => $investMoney],
        ],
        'tax_year_paychecks' => [
            'about' => '0.6\'s tests only: with every 2026 paycheck split, each month\'s money in and money out both rise by these amounts, in the account the paycheck lands in.',
            'by_whose' => $deductions,
        ],
        'sums' => $sums,
        'checks' => ['total' => count($checks), 'failed' => $failed],
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($people, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if ($people['checks']['failed'] !== []) {
        fwrite(STDERR, "FAIL: these cross-checks failed:\n - ".implode("\n - ", $people['checks']['failed'])."\n");
        exit(1);
    }
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$people['checks']['total']." cross-checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.' ('.$people['checks']['total']." cross-checks pass)\n";
}

return $people;
