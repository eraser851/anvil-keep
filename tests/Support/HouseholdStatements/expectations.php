<?php

/*
 * The Moreno household's statements, net worth, reports and exports, worked out
 * by hand: Keep 0.3's expected figures (KEEP_0.3_PLAN.md, step 3).
 *
 * Like ../HouseholdYear/expectations.php, this script uses none of Keep's
 * classes and no framework. It reads ../HouseholdYear/year.json and
 * ../HouseholdRows.php (the 0.2 fixture, unchanged), statements.json (the
 * bank's side, written for 0.3) and the sample files in samples/, and does its
 * own arithmetic on whole cents. Run it after changing any of them:
 *
 *     php tests/Support/HouseholdStatements/expectations.php          writes expected.json
 *     php tests/Support/HouseholdStatements/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules it follows (the plan's W2, W3, W4, W6, W7, W8 and W10, with the
 * details the plan left open written down here):
 *
 * - The ledger is the 0.2 fixture's, built again here the same way: every row,
 *   both sides of every transfer, the split lines as year.json gives them.
 * - Statements (W6). Each account's statement ends on its closing day
 *   (statements.json), from November 2025 to October 2026. The first ones start
 *   from Keep's opening balance on October 31, 2025. A statement lists what posts
 *   after the previous statement's end and on or before its own: Keep's rows by
 *   their posted date (the row's own date unless statements.json says it posted
 *   later), and the bank's rows Keep doesn't have. Its closing balance is the
 *   previous closing plus what it lists.
 * - Reconciling a statement: the list shows every row of the account not yet
 *   reconciled and dated on or before the statement's end; the owner ticks what
 *   the statement lists. The ticked balance is the previous statement's closing
 *   plus what is ticked; the difference is the statement's closing less the
 *   ticked balance (plus: the statement says more than the ticks). Finishing
 *   needs a difference of exactly zero; unticked rows stay outstanding.
 * - Help with a difference ("likely missing"), in this order:
 *     1. rows whose amount is the difference (to tick, or ticked by mistake);
 *     2. two ticked rows with the same amount at most 5 days apart (a duplicate),
 *        when one of them would close the difference;
 *     3. when the difference divides by 9: "two figures may be swapped", with the
 *        ticked rows where swapping two neighbouring digits would close it, and
 *        the balance that was typed;
 *     4. unticked rows dated in the statement's last 5 days.
 * - Net worth (W3, W8): every account's balance at each month end, archived
 *   accounts included, in Home's four groups. October's is today's (October 24):
 *   nothing in the fixture is dated after it.
 * - Reports (W8): spending by category by month counts split lines in their own
 *   categories, refunds lower their category, transfers are left out, and money
 *   out that needs a category is its own line, as Budget's actuals do. Money in
 *   and out by month is every row that is not a transfer. Because both sides of
 *   every transfer are in tracked accounts, a month's net worth changes by
 *   exactly money in less money out.
 * - The export (W7): one row per transaction, or per split line with the
 *   transaction's id and the line's number; the memo of a split line is the
 *   line's own, or the transaction's when the line has none. A text cell that
 *   begins with =, +, -, @, a tab or a carriage return gets a leading
 *   apostrophe. Amounts are plain decimals with a dot. UTF-8 with a byte-order
 *   mark, CRLF line ends, RFC 4180 quoting. Ids are Keep's and are not known
 *   here: "{id}" stands for one, the same in every line of one transaction.
 * - Hand-typed matches (W4): same account and amount, dates at most 5 days apart.
 * - Reused bank ids (W2): same id with the same date and amount is already in
 *   Keep; same id with another date or amount is new, with "The bank reused this
 *   id"; a row with a new id whose date, amount and bank text equal a row's in
 *   Keep is already in Keep. Every skipped row has "Import anyway".
 * - Other apps (W10): statements.json "other_apps.rule".
 */

$statements = (static function (): array {
    $here = __DIR__;
    $year = json_decode((string) file_get_contents($here.'/../HouseholdYear/year.json'), true, 512, JSON_THROW_ON_ERROR);
    $october = require $here.'/../HouseholdRows.php';
    $s = json_decode((string) file_get_contents($here.'/statements.json'), true, 512, JSON_THROW_ON_ERROR);
    $today = $year['today'];
    $SEP = " \u{203A} ";

    // ---------- small helpers ----------
    $days = static fn (string $date): int => intdiv((int) (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))->getTimestamp(), 86400);
    $addDays = static fn (string $date, int $n): string => (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $monthEnd = static fn (string $month): string => (new DateTimeImmutable($month.'-01 00:00:00', new DateTimeZone('UTC')))->format('Y-m-t');
    $decimal = static function (int $cents): string {
        $sign = $cents < 0 ? '-' : '';
        $a = abs($cents);

        return $sign.intdiv($a, 100).'.'.str_pad((string) ($a % 100), 2, '0', STR_PAD_LEFT);
    };
    // "$1,650.00", "-1,650.00", "2840.15", "0.62" to cents, without floating point.
    $cents = static function (string $text): int {
        $t = str_replace(['$', ',', ' '], '', trim($text));
        $negative = str_starts_with($t, '-');
        $t = ltrim($t, '+-');
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $t, $m)) {
            throw new RuntimeException("Not an amount: {$text}");
        }
        $value = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');

        return $negative ? -$value : $value;
    };
    $months = $s['months'];

    // ---------- the ledger (the 0.2 fixture, both sides of every transfer) ----------
    $ledger = [];
    $add = static function (array $t) use (&$ledger): void {
        $t['n'] = count($ledger) + 1;
        $ledger[] = $t + ['split' => null, 'transfer' => null, 'memo' => null, 'category' => null];
    };
    $shown = static fn (?string $bank, ?string $payee): string => ($bank === null || $payee !== $bank) ? (string) $payee : ($year['tidy'][$bank] ?? throw new RuntimeException("No tidy payee for {$bank}"));
    $octoberSplits = [];
    foreach ($year['october_splits'] as $x) {
        $octoberSplits[$x['date'].'|'.$x['account'].'|'.$x['bank'].'|'.$x['amount']] = $x['split'];
    }
    foreach (array_merge($year['rows'], $year['from_files']) as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'payee' => $shown($r['bank'], $r['payee']), 'amount' => $r['amount'], 'category' => $r['category'], 'memo' => $r['memo'] ?? null, 'split' => $r['split'] ?? null]);
    }
    foreach ($year['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['account'], 'bank' => $t['bank'], 'payee' => $shown($t['bank'], $t['bank']), 'amount' => $t['amount'], 'transfer' => $t['other']]);
        $add(['date' => $t['other_date'], 'account' => $t['other'], 'bank' => $t['other_bank'], 'payee' => $t['other_bank'] === null ? $t['other_payee'] : $shown($t['other_bank'], $t['other_bank']), 'amount' => -$t['amount'], 'transfer' => $t['account']]);
    }
    foreach ($october['rows'] as $r) {
        $add(['date' => $r['date'], 'account' => $r['account'], 'bank' => $r['bank'], 'payee' => $shown($r['bank'], $r['payee']), 'amount' => $r['amount'], 'category' => $r['category'], 'memo' => $r['memo'], 'split' => $octoberSplits[$r['date'].'|'.$r['account'].'|'.$r['bank'].'|'.$r['amount']] ?? null]);
    }
    foreach ($october['transfers'] as $t) {
        $add(['date' => $t['date'], 'account' => $t['from'], 'bank' => $t['from_bank'], 'payee' => $shown($t['from_bank'], $t['from_bank']), 'amount' => -$t['amount'], 'transfer' => $t['to']]);
        $bank = $t['to_source'] === 'marked' ? null : $t['to_payee'];
        $add(['date' => $t['to_date'], 'account' => $t['to'], 'bank' => $bank, 'payee' => $bank === null ? $t['to_payee'] : $shown($bank, $bank), 'amount' => $t['amount'], 'transfer' => $t['from']]);
    }
    usort($ledger, static fn (array $a, array $b): int => [$a['date'], $a['n']] <=> [$b['date'], $b['n']]);
    foreach ($ledger as $t) {
        if ($t['date'] > $today) {
            throw new RuntimeException("A row after today: {$t['date']}");
        }
    }
    $names = [];
    foreach ($october['accounts'] as $a) {
        $names[$a['key']] = $a['name'];
    }
    $kinds = [];
    foreach ($october['accounts'] as $a) {
        $kinds[$a['key']] = $a['kind'];
    }
    $opening = $year['opening'];
    $balanceOn = static function (string $account, string $day) use ($ledger, $opening): int {
        $b = $opening[$account];
        foreach ($ledger as $t) {
            if ($t['account'] === $account && $t['date'] <= $day) {
                $b += $t['amount'];
            }
        }

        return $b;
    };
    foreach ($october['accounts'] as $a) {
        if ($balanceOn($a['key'], $today) !== $a['today']) {
            throw new RuntimeException("{$a['key']}: today's balance is not HouseholdRows' {$a['today']}");
        }
    }

    // ---------- the posted dates ----------
    $find = static function (array $want) use ($ledger): int {
        $hits = [];
        foreach ($ledger as $i => $t) {
            if ($t['account'] === $want['account'] && $t['date'] === $want['date'] && $t['amount'] === $want['amount']
                && (isset($want['bank']) && ! isset($want['payee']) ? $t['bank'] === $want['bank'] : ($t['bank'] === null && $t['payee'] === $want['payee']))) {
                $hits[] = $i;
            }
        }
        if (count($hits) !== 1) {
            throw new RuntimeException('Not exactly one row for '.json_encode($want).': '.count($hits));
        }

        return $hits[0];
    };
    $posted = [];
    foreach ($s['timing']['posted_later'] as $p) {
        $i = $find($p);
        if ($p['posted'] <= $p['date']) {
            throw new RuntimeException('Posted before it was made: '.json_encode($p));
        }
        $posted[$i] = $p['posted'];
    }
    $typedBank = [];
    foreach ($s['timing']['typed_clears'] as $p) {
        $i = $find(['account' => $p['account'], 'date' => $p['date'], 'payee' => $p['payee'], 'amount' => $p['amount']]);
        $posted[$i] = $p['posted'];
        $typedBank[$i] = $p['bank'];
    }

    // ---------- the statements ----------
    $row = static fn (array $t, ?string $postedOn = null): array => array_filter(['date' => $t['date'], 'posted' => $postedOn !== null && $postedOn !== $t['date'] ? $postedOn : null, 'payee' => $t['payee'], 'bank' => $t['bank'], 'amount' => $t['amount'], 'typed' => $t['bank'] === null ? true : null], static fn ($v): bool => $v !== null);
    $sum = static fn (array $rows): int => array_sum(array_column($rows, 'amount'));
    $statementsOut = [];
    $reconciledOn = []; // ledger index => statement end
    foreach ($s['accounts'] as $account => $info) {
        $prevEnd = $s['starting_point']['date'];
        $prevClosing = $opening[$account];
        $bankOnlyToDate = 0;
        $list = [];
        foreach ($months as $month) {
            $end = sprintf('%s-%02d', $month, $info['closing_day']);
            $on = [];
            $cleared = [];
            $outstanding = [];
            $shownRows = [];
            foreach ($ledger as $i => $t) {
                if ($t['account'] !== $account) {
                    continue;
                }
                $p = $posted[$i] ?? $t['date'];
                if ($t['bank'] === null && ! isset($typedBank[$i])) {
                    throw new RuntimeException("A typed row in {$account} with no clearing date: {$t['date']} {$t['payee']}");
                }
                if ($p > $prevEnd && $p <= $end) {
                    $on[$i] = $row($t, $p);
                    $reconciledOn[$i] = $end;
                    if ($t['date'] <= $prevEnd) {
                        $cleared[] = $row($t, $p);
                    }
                }
                if ($t['date'] <= $end && $p > $end) {
                    $outstanding[] = $row($t, $p);
                }
                if ($t['date'] <= $end && $p > $prevEnd) {
                    $shownRows[] = $i;
                }
            }
            $bankOnly = array_values(array_filter($s['bank_only'], static fn (array $b): bool => $b['account'] === $account && $b['posted'] > $prevEnd && $b['posted'] <= $end));
            $bankOnlySum = array_sum(array_column($bankOnly, 'amount'));
            $bankOnlyToDate += $bankOnlySum;
            $closing = $prevClosing + $sum($on) + $bankOnlySum;
            $keepBalance = $balanceOn($account, $end);
            // The tie: Keep's balance = the statement's, less what only the bank has, plus what hasn't cleared.
            if ($keepBalance !== $closing - $bankOnlyToDate + $sum($outstanding)) {
                throw new RuntimeException("{$account} {$end}: Keep's balance does not tie to the statement");
            }
            $tickedBalance = $prevClosing + $sum($on);
            $onRows = array_values($on);
            $statement = [
                'month' => $month,
                'from' => $addDays($prevEnd, 1),
                'end' => $end,
                'opening' => $prevClosing,
                'closing' => $closing,
                'money_in' => array_sum(array_filter(array_merge(array_column($onRows, 'amount'), array_column($bankOnly, 'amount')), static fn (int $a): bool => $a > 0)),
                'money_out' => -array_sum(array_filter(array_merge(array_column($onRows, 'amount'), array_column($bankOnly, 'amount')), static fn (int $a): bool => $a < 0)),
                'lines' => count($onRows) + count($bankOnly),
                'keep_balance_on_end' => $keepBalance,
                'list_shown' => count($shownRows),
                'to_tick' => count($onRows),
                'ticked_balance' => $tickedBalance,
                'difference' => $closing - $tickedBalance,
                'on_statement' => $onRows,
                'cleared_from_before' => $cleared,
                'outstanding' => $outstanding,
                'bank_only' => array_map(static fn (array $b): array => ['posted' => $b['posted'], 'bank' => $b['bank'], 'amount' => $b['amount']], $bankOnly),
            ];
            if ($bankOnly !== []) {
                $statement['after_adding_what_the_bank_has'] = ['added' => array_map(static fn (array $b): array => $b['added_in_keep'] + ['amount' => $b['amount']], $bankOnly), 'ticked_balance' => $tickedBalance + $bankOnlySum, 'difference' => 0, 'keep_balance_on_end' => $keepBalance + $bankOnlyToDate];
            }
            $list[] = $statement;
            $prevEnd = $end;
            $prevClosing = $closing;
        }
        $statementsOut[$account] = ['name' => $info['name'], 'institution' => $info['institution'], 'closing_day' => $info['closing_day'], 'statements' => $list];
    }

    // ---------- help with a difference ----------
    $swaps = static function (int $amount): array {
        $digits = (string) abs($amount);
        $out = [];
        for ($k = 0; $k + 1 < strlen($digits); $k++) {
            if ($digits[$k] === $digits[$k + 1]) {
                continue;
            }
            $swapped = substr($digits, 0, $k).$digits[$k + 1].$digits[$k].substr($digits, $k + 2);
            $out[] = ($amount < 0 ? -1 : 1) * (int) $swapped;
        }

        return $out;
    };
    $help = static function (int $difference, array $ticked, array $unticked, string $end, ?int $typedBalance = null) use ($swaps, $days): array {
        $h = ['difference' => $difference, 'amount_is_the_difference' => [], 'duplicates' => [], 'two_figures_swapped' => null, 'unticked_near_the_date' => []];
        foreach ([['ticked', $ticked], ['unticked', $unticked]] as [$state, $rows]) {
            foreach ($rows as $r) {
                // To tick an unticked row moves the ticked balance by its amount; to untick a ticked one, by minus it.
                if (($state === 'unticked' && $r['amount'] === $difference) || ($state === 'ticked' && -$r['amount'] === $difference)) {
                    $h['amount_is_the_difference'][] = $r + ['state' => $state];
                }
            }
        }
        for ($a = 0; $a < count($ticked); $a++) {
            for ($b = $a + 1; $b < count($ticked); $b++) {
                if ($ticked[$a]['amount'] === $ticked[$b]['amount'] && -$ticked[$a]['amount'] === $difference && abs($days($ticked[$a]['date']) - $days($ticked[$b]['date'])) <= 5) {
                    $h['duplicates'][] = [$ticked[$a], $ticked[$b]];
                }
            }
        }
        if ($difference !== 0 && $difference % 9 === 0) {
            $rows = [];
            foreach ($ticked as $r) {
                foreach ($swaps($r['amount']) as $other) {
                    if ($other - $r['amount'] === $difference) {
                        $rows[] = $r + ['statement_may_say' => $other];
                    }
                }
            }
            $h['two_figures_swapped'] = ['rows' => $rows, 'typed_balance' => $typedBalance];
        }
        foreach ($unticked as $r) {
            if ($days($end) - $days($r['date']) < 5) {
                $h['unticked_near_the_date'][] = $r;
            }
        }

        return $h;
    };
    $statementOf = static function (string $account, string $month) use (&$statementsOut): array {
        foreach ($statementsOut[$account]['statements'] as $st) {
            if ($st['month'] === $month) {
                return $st;
            }
        }
        throw new RuntimeException("No statement {$account} {$month}");
    };

    // The October checking statement: the fee only the bank has.
    $oct = $statementOf('chk', '2026-10');
    $feeCase = [
        'account' => 'chk', 'month' => '2026-10', 'end' => $oct['end'],
        'help' => $help($oct['difference'], $oct['on_statement'], $oct['outstanding'], $oct['end']),
        'then' => 'Add the fee as it is on the statement (typed by hand, dated October 20), tick it: the difference is $0.00 and the statement can be finished.',
        'after' => $oct['after_adding_what_the_bank_has'],
        'still_outstanding' => $oct['outstanding'],
    ];

    // The duplicate: March's card statement with the typed copy of Fentons Creamery.
    $d = $s['scenarios']['duplicate'];
    $mar = $statementOf($d['account'], $d['month']);
    $typedCopy = ['date' => $d['typed']['date'], 'payee' => $d['typed']['payee'], 'amount' => $d['typed']['amount'], 'typed' => true];
    $tickedAll = array_merge($mar['on_statement'], [$typedCopy]);
    usort($tickedAll, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
    $dupDifference = $mar['closing'] - ($mar['opening'] + $sum($tickedAll));
    $duplicateCase = [
        'account' => $d['account'], 'month' => $d['month'], 'end' => $mar['end'],
        'typed' => $d['typed'],
        'list_shown' => $mar['list_shown'] + 1,
        'ticked_everything' => ['ticked_balance' => $mar['opening'] + $sum($tickedAll), 'difference' => $dupDifference],
        'help' => $help($dupDifference, $tickedAll, $mar['outstanding'], $mar['end']),
        'then' => 'Delete the typed copy (or untick it): the difference is $0.00.',
        'after' => ['ticked_balance' => $mar['ticked_balance'], 'difference' => 0],
    ];

    // The transposed figures: June's checking statement, its balance typed with two digits swapped.
    $t = $s['scenarios']['transposed'];
    $jun = $statementOf($t['account'], $t['month']);
    $dollars = (string) intdiv(abs($jun['closing']), 100);
    $typedBalance = null;
    // The last two digits of the dollars, swapped (they differ in June: the script stops if not).
    $k = strlen($dollars) - 2;
    if ($dollars[$k] === $dollars[$k + 1]) {
        throw new RuntimeException('The last two dollar digits of the June statement are equal');
    }
    $typedDollars = substr($dollars, 0, $k).$dollars[$k + 1].$dollars[$k];
    $typedBalance = ($jun['closing'] < 0 ? -1 : 1) * ((int) $typedDollars * 100 + abs($jun['closing']) % 100);
    $transposedCase = [
        'account' => $t['account'], 'month' => $t['month'], 'end' => $jun['end'],
        'statement_says' => $jun['closing'],
        'typed' => $typedBalance,
        'difference' => $typedBalance - $jun['ticked_balance'],
        'help' => $help($typedBalance - $jun['ticked_balance'], $jun['on_statement'], $jun['outstanding'], $jun['end'], $typedBalance),
        'then' => 'Type the balance as the statement prints it: the difference is $0.00.',
    ];

    // The OFX balance offered when starting the card's reconciliation (the latest import that carries one).
    $offered = ['account' => 'visa', 'balance' => -128457, 'as_of' => '2026-10-23', 'file' => 'lakeshore-oct-2026.qfx', 'keep_balance_that_day' => $balanceOn('visa', '2026-10-23')];

    // ---------- net worth at each month end, by Home's groups ----------
    $groupsOf = ['Checking, savings and cash' => ['checking', 'savings', 'cash'], 'Credit cards' => ['credit'], 'Loans' => ['loan'], 'Other' => ['other']];
    $ends = [];
    foreach ($months as $month) {
        $ends[$month] = $monthEnd($month) > $today ? $today : $monthEnd($month);
    }
    $netWorth = [];
    $previous = array_sum($opening);
    foreach ($ends as $month => $day) {
        $groups = [];
        $byAccount = [];
        foreach ($groupsOf as $label => $members) {
            $total = 0;
            foreach ($october['accounts'] as $a) {
                if (in_array($a['kind'], $members, true)) {
                    $byAccount[$a['key']] = $balanceOn($a['key'], $day);
                    $total += $byAccount[$a['key']];
                }
            }
            $groups[$label] = $total;
        }
        $total = array_sum($groups);
        $own = array_sum(array_filter($byAccount, static fn (int $b): bool => $b > 0));
        $netWorth[$month] = ['day' => $day, 'groups' => $groups, 'accounts' => $byAccount, 'archived' => ['College checking' => 0, 'Fuel Rewards card' => 0], 'own' => $own, 'owe' => $own - $total, 'net_worth' => $total, 'change' => $total - $previous];
        $previous = $total;
    }

    // ---------- reports ----------
    $lines = static function (array $t): array {
        if ($t['split'] !== null) {
            if (array_sum(array_column($t['split'], 1)) !== $t['amount']) {
                throw new RuntimeException("Split of {$t['date']} {$t['payee']} does not add up");
            }

            return array_map(static fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => $l[2] ?? null], $t['split']);
        }

        return [['category' => $t['category'], 'amount' => $t['amount'], 'memo' => null]];
    };
    $isIn = static fn (?string $c): bool => $c !== null && str_starts_with($c, 'Income'.$SEP);
    $spending = ['months' => $months, 'categories' => [], 'needs_a_category' => [], 'groups' => [], 'totals' => [], 'range_total' => 0];
    $inOut = ['months' => [], 'range' => ['in' => 0, 'out' => 0, 'net' => 0]];
    foreach ($months as $month) {
        $out = [];
        $needs = 0;
        $in = 0;
        $outAll = 0;
        foreach ($ledger as $t) {
            if ($t['transfer'] !== null || ! str_starts_with($t['date'], $month)) {
                continue;
            }
            foreach ($lines($t) as $l) {
                if ($l['category'] === null) {
                    $l['amount'] > 0 ? $in += $l['amount'] : $needs -= $l['amount'];
                } elseif ($isIn($l['category'])) {
                    $in += $l['amount'];
                } else {
                    $out[$l['category']] = ($out[$l['category']] ?? 0) - $l['amount'];
                }
            }
        }
        $outAll = array_sum($out) + $needs;
        foreach ($out as $c => $v) {
            $spending['categories'][$c][$month] = $v;
        }
        $spending['needs_a_category'][$month] = $needs;
        $spending['totals'][$month] = $outAll;
        $inOut['months'][$month] = ['in' => $in, 'out' => $outAll, 'net' => $in - $outAll];
        $inOut['range']['in'] += $in;
        $inOut['range']['out'] += $outAll;
    }
    $inOut['range']['net'] = $inOut['range']['in'] - $inOut['range']['out'];
    ksort($spending['categories']);
    foreach ($spending['categories'] as $c => $byMonth) {
        foreach ($months as $month) {
            $spending['categories'][$c][$month] ??= 0;
        }
        ksort($spending['categories'][$c]);
        $g = explode($SEP, $c)[0];
        foreach ($months as $month) {
            $spending['groups'][$g][$month] = ($spending['groups'][$g][$month] ?? 0) + $spending['categories'][$c][$month];
        }
    }
    $spending['category_totals'] = array_map('array_sum', $spending['categories']);
    $spending['group_totals'] = array_map('array_sum', $spending['groups']);
    $spending['range_total'] = array_sum($spending['totals']);
    foreach ($months as $month) {
        if ($netWorth[$month]['change'] !== $inOut['months'][$month]['net']) {
            throw new RuntimeException("{$month}: net worth changed by {$netWorth[$month]['change']}, money in less out is {$inOut['months'][$month]['net']}");
        }
    }
    $home = [];
    foreach (array_slice($months, -6) as $month) {
        $home[$month] = $inOut['months'][$month];
    }
    $reports = [
        'range' => ['from' => $months[0], 'to' => end($months)],
        'spending_by_category' => $spending,
        'money_in_and_out' => $inOut,
        'net_worth' => array_map(static fn (array $n): array => ['day' => $n['day'], 'groups' => $n['groups'], 'net_worth' => $n['net_worth'], 'change' => $n['change']], $netWorth),
        'home_six_months' => $home,
        'ties' => [
            'spending_by_category' => 'Each cell equals ../HouseholdYear/expected.json actuals[month].out[category] (zero where absent); "needs a category" equals actuals[month].needs_category_out; each month total equals actuals[month].total_out, and, from January (the first budget month), budget[month].total_out, and budget[month].categories[c].actual for each budgeted category.',
            'money_in_and_out' => 'In equals actuals[month].total_in, out equals actuals[month].total_out (transfers left out on both sides).',
            'net_worth' => 'Each month end equals the sum of ../HouseholdYear/expected.json balances[day] (October: balances["2026-10-24"]); each change equals that month\'s money in less money out.',
        ],
    ];

    // ---------- the export of October ----------
    $e = $s['export'];
    $memoAt = $find(['account' => $e['memo_change']['account'], 'date' => $e['memo_change']['date'], 'bank' => $e['memo_change']['bank'], 'amount' => $e['memo_change']['amount']]);
    $exportLedger = $ledger;
    $exportLedger[$memoAt]['memo'] = $e['memo_change']['memo'];
    $cell = static function (?string $v, bool $text = true): string {
        $v ??= '';
        if ($text && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $v = "'".$v;
        }

        return preg_match('/[",\r\n]/', $v) || ($v !== '' && ($v[0] === ' ' || str_ends_with($v, ' '))) ? '"'.str_replace('"', '""', $v).'"' : $v;
    };
    $header = ['Date', 'Account', 'Payee', 'Bank text', 'Category', 'Memo', 'Amount', 'Currency', 'Transfer account', 'Reconciled', 'Transaction id', 'Split line', 'Bank id'];
    $exportRows = [];
    foreach ($exportLedger as $i => $t) {
        if (! str_starts_with($t['date'], $e['month'])) {
            continue;
        }
        $split = $t['split'] !== null ? $lines($t) : null;
        foreach ($split ?? [['category' => $t['category'], 'amount' => $t['amount'], 'memo' => null]] as $k => $l) {
            $exportRows[] = ['i' => $i, 'cells' => [
                $cell($t['date'], false), $cell($names[$t['account']]), $cell($t['payee']), $cell($t['bank']), $cell($l['category']),
                $cell($l['memo'] ?? $t['memo']), $cell($decimal($l['amount']), false), 'USD', $cell($t['transfer'] !== null ? $names[$t['transfer']] : null),
                $cell($reconciledOn[$i] ?? null, false), '{id}', $split !== null ? (string) ($k + 1) : '', '',
            ], 'amount' => $l['amount']];
        }
    }
    $pick = static function (string $date, string $bank) use ($exportRows, $exportLedger): array {
        return array_values(array_map(static fn (array $r): string => implode(',', $r['cells']), array_filter($exportRows, static fn (array $r): bool => $exportLedger[$r['i']]['date'] === $date && $exportLedger[$r['i']]['bank'] === $bank)));
    };
    $sample = array_merge($pick('2026-10-12', 'OAKLAND ZOO TICKETS OAKLAND CA'), $pick('2026-10-18', 'COSTCO WHSE #0123 SAN LEANDRO CA'));
    $export = [
        'month' => $e['month'],
        'encoding' => 'UTF-8 with a byte-order mark; CRLF line ends',
        'header' => implode(',', $header),
        'sample_rows' => $sample,
        'rows' => count($exportRows),
        'transactions' => count(array_unique(array_column($exportRows, 'i'))),
        'split_lines' => count(array_filter($exportRows, static fn (array $r): bool => $r['cells'][11] !== '')),
        'sum_of_amounts' => array_sum(array_column($exportRows, 'amount')), // the transfers cancel out: October's money in less money out
        'formula_safe' => ['memo' => $e['memo_change']['memo'], 'written' => $cell($e['memo_change']['memo'])],
        'round_trip' => 'Imported back through the mapped CSV import (Date, Payee, Category, Memo, Amount), the October rows give the same money in, money out and spending by category as reports.money_in_and_out["2026-10"] and spending_by_category; the memo opens as text beginning with "=".',
    ];

    // ---------- the import scenarios ----------
    $w4 = [
        'file' => $s['imports']['w4_typed_match']['file'],
        'rows' => [
            ['date' => '2026-10-23', 'bank' => 'AMC BAY STREET 16 EMERYVILLE CA', 'amount' => -3225, 'review' => 'Already in Keep', 'ticked' => false, 'import_anyway' => true],
            ['date' => '2026-10-24', 'bank' => 'CHECK 1043', 'amount' => -12000, 'review' => 'Looks like one you typed', 'ticked' => false, 'typed' => ['date' => '2026-10-19', 'payee' => 'Riverside Piano Studio', 'category' => 'Kids'.$SEP.'Lessons', 'memo' => 'Check 1043, October lessons'], 'days_apart' => $days('2026-10-24') - $days('2026-10-19')],
            ['date' => '2026-10-26', 'bank' => 'SHELL OIL 57442 OAKLAND CA', 'amount' => -4611, 'review' => 'New', 'ticked' => true],
        ],
        'balance_before' => $balanceOn('chk', $today),
        'balance_if_matched' => $balanceOn('chk', $today) - 4611,
        'balance_if_imported_as_new' => $balanceOn('chk', $today) - 4611 - 12000,
        'matched_keeps' => ['payee' => 'Riverside Piano Studio', 'category' => 'Kids'.$SEP.'Lessons', 'memo' => 'Check 1043, October lessons'],
        'matched_takes' => ['bank' => 'CHECK 1043'],
    ];
    $mcToday = $balanceOn('mc', $today);
    $w2 = [
        'files' => $s['imports']['w2_reused_ids']['files'],
        'first' => [
            'rows' => [
                ['id' => '1', 'date' => '2026-10-25', 'bank' => 'SAFEWAY #1711 OAKLAND CA', 'amount' => -3187, 'review' => 'New'],
                ['id' => '2', 'date' => '2026-10-24', 'bank' => 'PEETS COFFEE 0412 OAKLAND CA', 'amount' => -525, 'review' => 'New'],
            ],
            'balance_after' => $mcToday - 3187 - 525,
            'bank_says' => -35552,
        ],
        'second' => [
            'rows' => [
                ['id' => '1', 'date' => '2026-10-27', 'bank' => 'LYFT *RIDE TUE 6PM', 'amount' => -1680, 'review' => 'New', 'note' => 'The bank reused this id', 'ticked' => true],
                ['id' => '2', 'date' => '2026-10-26', 'bank' => 'CHIPOTLE 2291 OAKLAND CA', 'amount' => -2291, 'review' => 'New', 'note' => 'The bank reused this id', 'ticked' => true],
                ['id' => '3', 'date' => '2026-10-25', 'bank' => 'SAFEWAY #1711 OAKLAND CA', 'amount' => -3187, 'review' => 'Already in Keep', 'ticked' => false, 'import_anyway' => true],
                ['id' => '4', 'date' => '2026-10-24', 'bank' => 'PEETS COFFEE 0412 OAKLAND CA', 'amount' => -525, 'review' => 'Already in Keep', 'ticked' => false, 'import_anyway' => true],
            ],
            'balance_after' => $mcToday - 3187 - 525 - 1680 - 2291,
            'bank_says' => -39523,
            'with_0_2' => ['new' => 0, 'balance_after' => $mcToday - 3187 - 525, 'short_by' => -1680 - 2291],
        ],
    ];
    foreach ([$w2['first'], $w2['second']] as $f) {
        if ($f['balance_after'] !== $f['bank_says']) {
            throw new RuntimeException('W2: Keep\'s balance after the import is not the file\'s');
        }
    }

    // ---------- files from other apps ----------
    $starter = ['Income' => ['Paycheck', 'Interest', 'Gifts received', 'Other income'], 'Home' => ['Rent or mortgage', 'Home improvement', 'Furniture'], 'Bills' => ['Utilities', 'Internet', 'Phone', 'Insurance'], 'Food' => ['Groceries', 'Dining out'], 'Transportation' => ['Fuel', 'Transit', 'Rideshare', 'Car maintenance'], 'Shopping' => ['Household', 'Clothing'], 'Health' => ['Pharmacy', 'Doctor'], 'Fun' => ['Subscriptions', 'Entertainment', 'Travel'], 'Kids' => ['School', 'Lessons', 'Childcare'], 'Giving' => ['Gifts', 'Donations']];
    $suggest = static function (string $source) use ($starter, $SEP): ?string {
        $last = strtolower(trim((string) preg_replace('/^.*:\s*/', '', $source)));
        $hits = [];
        foreach ($starter as $g => $cats) {
            foreach ($cats as $c) {
                if (strtolower($c) === $last) {
                    $hits[] = $g.$SEP.$c;
                }
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    };
    $readCsv = static function (string $file): array {
        $text = (string) file_get_contents($file);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), preg_split('/\r\n|\n/', trim($text)));
        $head = array_shift($rows);

        return array_map(static fn (array $r): array => array_combine($head, $r), $rows);
    };
    $other = [];
    foreach ($s['other_apps']['files'] as $key => $f) {
        $path = $here.'/'.$f['file'];
        $rows = [];
        if ($key === 'ynab') {
            foreach ($readCsv($path) as $r) {
                $transfer = str_starts_with($r['Payee'], 'Transfer : ') ? substr($r['Payee'], 11) : null;
                $rows[] = ['date' => DateTimeImmutable::createFromFormat('!m/d/Y', $r['Date'])->format('Y-m-d'), 'payee' => $r['Payee'], 'source' => $r['Category Group/Category'] === '' ? null : $r['Category Group/Category'], 'transfer' => $transfer, 'memo' => $r['Memo'] === '' ? null : $r['Memo'], 'lines' => null, 'amount' => $cents($r['Inflow']) - $cents($r['Outflow'])];
            }
        } elseif ($key === 'mint') {
            foreach ($readCsv($path) as $r) {
                $amount = $cents($r['Amount']) * ($r['Transaction Type'] === 'debit' ? -1 : 1);
                $rows[] = ['date' => DateTimeImmutable::createFromFormat('!n/d/Y', $r['Date'])->format('Y-m-d'), 'payee' => $r['Description'], 'source' => $r['Category'] === 'Transfer' ? null : $r['Category'], 'transfer' => $r['Category'] === 'Transfer' ? 'Rainy Day Savings' : null, 'memo' => $r['Notes'] === '' ? null : $r['Notes'], 'lines' => null, 'amount' => $amount];
            }
        } elseif ($key === 'monarch') {
            foreach ($readCsv($path) as $r) {
                $rows[] = ['date' => $r['Date'], 'payee' => $r['Merchant'], 'source' => $r['Category'] === 'Transfer' ? null : $r['Category'], 'transfer' => $r['Category'] === 'Transfer' ? $r['Merchant'] : null, 'memo' => $r['Notes'] === '' ? null : $r['Notes'], 'lines' => null, 'amount' => $cents($r['Amount'])];
            }
            usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
        } else {
            $current = [];
            foreach (preg_split('/\r\n|\n/', trim((string) file_get_contents($path))) as $line) {
                if ($line === '' || $line[0] === '!') {
                    continue;
                }
                $code = $line[0];
                $value = substr($line, 1);
                if ($code === '^') {
                    $date = preg_match("~^(\d{1,2})/\s?(\d{1,2})'(\d{2})$~", $current['D'], $m) ? sprintf('20%02d-%02d-%02d', $m[3], $m[1], $m[2]) : DateTimeImmutable::createFromFormat('!m/d/Y', $current['D'])->format('Y-m-d');
                    $l = $current['L'] ?? null;
                    $transfer = $l !== null && preg_match('/^\[(.*)\]$/', $l, $m) ? $m[1] : null;
                    $rows[] = ['date' => $date, 'payee' => $current['P'] ?? '', 'source' => $transfer === null ? $l : null, 'transfer' => $transfer, 'memo' => $current['M'] ?? null, 'lines' => $current['S'] ?? null, 'amount' => $cents($current['T'])];
                    $current = [];
                } elseif ($code === 'S') {
                    $current['S'][] = ['source' => $value, 'memo' => null, 'amount' => 0];
                } elseif ($code === 'E') {
                    $current['S'][count($current['S']) - 1]['memo'] = $value;
                } elseif ($code === '$') {
                    $current['S'][count($current['S']) - 1]['amount'] = $cents($value);
                } else {
                    $current[$code] = $value;
                }
            }
        }
        $sources = [];
        foreach ($rows as $r) {
            foreach ($r['lines'] ?? [['source' => $r['source']]] as $l) {
                if ($l['source'] !== null) {
                    $sources[$l['source']] = true;
                }
            }
        }
        $mapping = [];
        foreach (array_keys($sources) as $source) {
            $suggested = $suggest($source);
            $mapping[$source] = $suggested !== null ? ['to' => $suggested, 'how' => 'suggested'] : ['to' => $f['choices'][$source] ?? throw new RuntimeException("{$key}: no choice for {$source}"), 'how' => 'chosen'];
        }
        $byCategory = [];
        $in = 0;
        $out = 0;
        $transfers = 0;
        foreach ($rows as $r) {
            if ($r['lines'] !== null && array_sum(array_column($r['lines'], 'amount')) !== $r['amount']) {
                throw new RuntimeException("{$key}: split lines do not add up");
            }
            if ($r['transfer'] !== null) {
                $transfers++;

                continue;
            }
            $r['amount'] > 0 ? $in += $r['amount'] : $out -= $r['amount'];
            foreach ($r['lines'] ?? [['source' => $r['source'], 'amount' => $r['amount']]] as $l) {
                $to = $mapping[$l['source']]['to'];
                $byCategory[$to] = ($byCategory[$to] ?? 0) + $l['amount'];
            }
        }
        ksort($byCategory);
        $other[$key] = [
            'file' => $f['file'], 'preset' => $f['preset'], 'date_format' => $f['date_format'], 'money' => $f['money'],
            'transactions' => count($rows), 'split' => count(array_filter($rows, static fn (array $r): bool => $r['lines'] !== null)),
            'first' => $rows[0]['date'], 'last' => end($rows)['date'],
            'money_in' => $in, 'money_out' => $out, 'transfers' => $transfers, 'transfer_to' => 'Rainy Day Savings',
            'mapping' => $mapping, 'by_category' => $byCategory,
            'memo_with_quotes' => 'Lunch, "the usual"',
        ];
    }

    return [
        'about' => 'Worked out by tests/Support/HouseholdStatements/expectations.php from ../HouseholdYear/year.json, ../HouseholdRows.php, statements.json and samples/, without Keep\'s code. Cents; money out is minus in balances and statements (a card owed is minus), plus in spending.',
        'today' => $today,
        'statements' => $statementsOut,
        'reconciling' => ['bank_fee' => $feeCase, 'duplicate' => $duplicateCase, 'transposed' => $transposedCase, 'ofx_balance_offered' => $offered],
        'net_worth' => $netWorth,
        'reports' => $reports,
        'export' => $export,
        'imports' => ['w4_typed_match' => $w4, 'w2_reused_ids' => $w2],
        'other_apps' => $other,
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($statements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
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

return $statements;
