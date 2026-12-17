<?php

/*
 * The Moreno household's tax year 2026, worked out by hand: Keep 0.6's
 * expected figures for tax tags, charitable giving, medical, estimated
 * payments and withholding, gains by tax year, money in by category and the
 * year-end package (KEEP_0.6_PLAN.md, section H). The plan is PROPOSED: these
 * figures follow its recommendations for Z1 to Z21, which Tony has not yet
 * approved, and change if he decides otherwise.
 *
 * Like the earlier expectations scripts, this one uses none of Keep's classes
 * and no framework. It reads tax.json beside it (the extension) and, for the
 * household's rows, ../HouseholdYear/year.json, ../HouseholdRows.php and the
 * new rows in tax.json; for investments, ../HouseholdInvest/invest.json and
 * the figures 0.5's script worked out (../HouseholdInvest/expected.json: each
 * investment account's cash rows and every sale piece), as 0.5's script read
 * the year's expected.json. ../HouseholdPlan/plan.json is read only for the
 * names of 0.4's two new accounts (they have no rows in 0.6's year).
 *
 * Money is whole cents in PHP integers; nothing is rounded anywhere (every
 * figure is a sum of whole cents). Run it after changing tax.json:
 *
 *     php tests/Support/HouseholdTax/expectations.php          writes expected.json
 *     php tests/Support/HouseholdTax/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array. Only 0.6's tests use
 * it; the year, October and the 0.4 and 0.5 extensions are unchanged by it.
 *
 * The rules (the plan's sections A, C to F and H, on its recommendations):
 *
 * - T1 A tag goes on a transaction that isn't split, or on a split line;
 *   never on a split transaction as a whole and never on a transfer. Trade
 *   legs are never tagged either (they are 0.5's cash of a buy or sale).
 * - T2 A tag counts the item's whole amount. Items keep the sign Keep stores
 *   (money out is minus). Every Taxes figure (a tag's total, medical, money
 *   given, withheld, paid) is shown as a positive amount of what it names, as
 *   Spending's "money out by category" report shows money out: it is minus the
 *   sum of the items, so a refund (plus) lowers it (decision Z21, proposed).
 * - T3 Tags reach items four ways, each recorded as who set it: a category's
 *   suggested tag ("category"), a rule's "add a tag" action ("rule", with the
 *   rule's order), by hand ("you"), and on a paycheck's withholding lines by
 *   hand ("you"). Each tag is on an item once. A tag the person removed is
 *   remembered and never added again by that rule.
 * - T4 Rules apply in their order to a transaction's bank text (contains or
 *   starts with, as written, capital letters as written). A rule's tag on a
 *   transaction that is later split goes to the lines the person chose.
 * - T5 An item counts in the calendar year of its date, unless it is moved
 *   to another tax year with a reason the person typed (Z5).
 * - T6 A payment counts in its own tax year, not its date's (section C). Its
 *   amount equals the money out of the transaction it is linked to.
 * - T7 Withholding is the paycheck lines tagged with a Withholding tag; its
 *   "withheld" figure is minus their sum (the lines are minus). A paycheck's
 *   Social Security, Medicare and before-tax premium lines carry no tag and
 *   count in no tag's total.
 * - T8 Medical is every item tagged with a Medical tag in the year, by payee
 *   and by the account that paid it. Charitable giving is every item tagged
 *   with a Charitable tag (money given is minus their sum) plus the gifts not
 *   in money typed by hand, at the value the person stated; a money gift with
 *   no linked document is marked "No document in the vault".
 * - T9 Gains: 0.5's sale pieces sold in the year, by term, each total the
 *   exact sum of its pieces; tax-advantaged and "basis missing" pieces listed
 *   apart and not added (Z10). Nothing is adjusted.
 * - T10 Money in by category: every transaction or split line in an Income
 *   category dated in the year, and money in with no category, as Spending
 *   counts them: transfers and trade legs are left out.
 * - T11 The package: one CSV row per item, numbered by its reference
 *   (TAG-1, MED-1, ...) in date order; every figure in the PDF is the exact sum
 *   of the "amount" of the CSV rows that carry its reference prefix. "amount"
 *   follows T2's rule for summaries; "recorded_amount" is the amount as Keep
 *   stores it (money out is minus), as 0.3's export writes it.
 */

$tax = (static function (): array {
    $here = __DIR__;
    $readJson = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $t = $readJson($here.'/tax.json');
    $year = $readJson($here.'/../HouseholdYear/year.json');
    $october = require $here.'/../HouseholdRows.php';
    $invest = $readJson($here.'/../HouseholdInvest/invest.json');
    $investExpected = $readJson($here.'/../HouseholdInvest/expected.json');
    $plan04 = $readJson($here.'/../HouseholdPlan/plan.json');
    $makeDocuments = require $here.'/documents.php';
    $taxYear = $t['tax_year'];

    $checks = [];
    $check = static function (string $what, bool $ok) use (&$checks): void {
        $checks[] = ['what' => $what, 'ok' => $ok];
    };

    // ---------- accounts ----------
    $accountNames = [];
    foreach ($october['accounts'] as $a) {
        $accountNames[$a['key']] = $a['name'];
    }
    foreach ($invest['new_accounts'] as $a) {
        $accountNames[$a['key']] = $a['name'];
    }
    foreach ($plan04['new_accounts'] as $a) {
        $accountNames[$a['key']] = $a['name'];
    }

    // ---------- the household's transactions ----------
    $payeeOf = static function (array $r) use ($year): string {
        $bank = $r['bank'] ?? null;
        if (($r['payee'] ?? null) !== null && $r['payee'] !== $bank) {
            return $r['payee'];
        }

        return $year['tidy'][$bank] ?? (string) $r['payee'];
    };

    $txns = []; // key => transaction
    $add = static function (string $key, array $r, string $source) use (&$txns, $payeeOf): void {
        $txns[$key] = [
            'key' => $key,
            'date' => $r['date'],
            'account' => $r['account'],
            'bank' => $r['bank'] ?? null,
            'amount' => $r['amount'],
            'payee' => $payeeOf($r),
            'category' => isset($r['split']) ? null : ($r['category'] ?? null),
            'memo' => $r['memo'] ?? null,
            'split' => isset($r['split']) ? array_map(static fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => $l[2] ?? null, 'tag' => null], $r['split']) : null,
            'source' => $source,
            'trade_leg' => false,
        ];
    };
    foreach ($year['rows'] as $i => $r) {
        $add('Y'.$i, $r, 'year');
    }
    foreach ($year['from_files'] as $i => $r) {
        $add('F'.$i, $r, 'year');
    }
    foreach ($october['rows'] as $i => $r) {
        $add('O'.$i, $r, 'october');
    }
    foreach ($year['october_splits'] as $s) {
        $found = array_values(array_filter(array_keys($txns), static fn (string $k): bool => $txns[$k]['source'] === 'october' && $txns[$k]['date'] === $s['date'] && $txns[$k]['account'] === $s['account'] && $txns[$k]['amount'] === $s['amount']));
        $check('October split '.$s['date'].' found once', count($found) === 1);
        $txns[$found[0]]['split'] = array_map(static fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => $l[2] ?? null, 'tag' => null], $s['split']);
        $txns[$found[0]]['category'] = null;
    }
    $latestBefore = max(array_column($txns, 'date'));
    $check('nothing in the year or October is dated after October 24, 2026', $latestBefore <= '2026-10-24');
    foreach ($t['new_rows'] as $r) {
        $check('new row '.$r['id'].' is dated after October 24, 2026', $r['date'] > '2026-10-24');
        $add($r['id'], $r, 'new');
    }
    // 0.5's cash rows: dividends and interest count as money in; trade legs never.
    foreach ($investExpected['cash'] as $acct => $rows) {
        foreach ($rows as $i => $r) {
            $txns['I'.$acct.$i] = [
                'key' => 'I'.$acct.$i, 'date' => $r['date'], 'account' => $acct, 'bank' => null, 'amount' => $r['amount'],
                'payee' => $r['what'], 'category' => $r['category'], 'memo' => null, 'split' => null, 'source' => 'invest', 'trade_leg' => $r['trade_leg'],
            ];
        }
    }

    $find = static function (array $ref) use (&$txns): string {
        $found = array_values(array_filter(array_keys($txns), static fn (string $k): bool => $txns[$k]['date'] === $ref['date'] && $txns[$k]['account'] === $ref['account'] && $txns[$k]['amount'] === $ref['amount'] && $txns[$k]['source'] !== 'invest'));
        if (count($found) !== 1) {
            throw new RuntimeException('Not exactly one row for '.json_encode($ref));
        }

        return $found[0];
    };

    // ---------- the paychecks of 2026, split (amount unchanged) ----------
    $paychecks = 0;
    $withholdingByMonth = [];
    $deductionsByMonth = [];
    $untaggedLines = [];
    foreach ($txns as $k => $x) {
        if ($x['bank'] !== null && str_starts_with($x['bank'], 'BRIGHTLINE LOGISTICS PAYROLL') && substr($x['date'], 0, 4) === $taxYear) {
            $lines = $t['paycheck_splits']['by_amount'][(string) $x['amount']] ?? throw new RuntimeException('No split for paycheck '.$x['date'].' '.$x['amount']);
            $check('paycheck '.$x['date'].': its lines add up to the deposit', array_sum(array_column($lines, 1)) === $x['amount']);
            $check('paycheck '.$x['date'].' was not split before', $x['split'] === null);
            $txns[$k]['split'] = array_map(static fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => $l[2], 'tag' => $l[3]], $lines);
            $txns[$k]['category'] = null;
            $paychecks++;
            $ym = substr($x['date'], 0, 7);
            foreach ($lines as $l) {
                if ($l[3] !== null && $t['tags'][array_search($l[3], array_column($t['tags'], 'key'), true)]['purpose'] === 'withholding') {
                    $withholdingByMonth[$ym] = ($withholdingByMonth[$ym] ?? 0) - $l[1];
                }
                if ($l[3] === null && $l[1] < 0) {
                    $untaggedLines[] = $l[0];
                }
            }
            $deductionsByMonth[$ym] = ($deductionsByMonth[$ym] ?? 0) + $lines[0][1] - $x['amount'];
            $check('paycheck '.$x['date'].': Social Security is 6.2% and Medicare 1.45% of gross pay, to the cent', -$lines[3][1] * 1000 === $lines[0][1] * 62 && -$lines[4][1] * 10000 === $lines[0][1] * 145);
        }
    }
    ksort($withholdingByMonth);
    ksort($deductionsByMonth);
    $check('26 paychecks in 2026 (every two weeks)', $paychecks === 26);

    // ---------- tags (T1 to T5) ----------
    $tags = [];
    foreach ($t['tags'] as $tag) {
        $tags[$tag['key']] = $tag;
    }
    $links = []; // "txnKey|line|tag" => link
    $link = static function (string $txn, ?int $line, string $tag, string $setBy, ?int $rule = null) use (&$links, &$txns): void {
        $id = $txn.'|'.($line ?? '-').'|'.$tag;
        if (isset($links[$id])) {
            throw new RuntimeException('A tag twice on one item: '.$id);
        }
        if ($txns[$txn]['split'] !== null && $line === null) {
            throw new RuntimeException('A tag on a split transaction as a whole: '.$txn);
        }
        if ($txns[$txn]['trade_leg']) {
            throw new RuntimeException('A tag on a trade leg: '.$txn);
        }
        $links[$id] = ['txn' => $txn, 'line' => $line, 'tag' => $tag, 'set_by' => $setBy, 'rule' => $rule, 'moved_to' => null, 'reason' => null];
    };

    // A category's suggested tag (on a whole transaction, or on each split line in the category).
    $suggest = [];
    foreach ($t['category_suggestions'] as $s) {
        $suggest[$s['category']] = $s['tag'];
    }
    foreach ($txns as $k => $x) {
        if ($x['source'] === 'invest') {
            continue;
        }
        if ($x['split'] === null) {
            if (isset($suggest[$x['category']])) {
                $link($k, null, $suggest[$x['category']], 'category');
            }
        } else {
            foreach ($x['split'] as $n => $l) {
                if (isset($suggest[$l['category']])) {
                    $link($k, $n + 1, $suggest[$l['category']], 'category');
                }
                if ($l['tag'] !== null) {
                    $link($k, $n + 1, $l['tag'], $t['paycheck_splits']['set_by']);
                }
            }
        }
    }

    // Rules, in order (T4); removed tags stay removed; a split transaction's lines as chosen.
    $dismissed = [];
    foreach ($t['dismissed'] as $d) {
        $dismissed[$find($d['row']).'|'.$d['tag']] = $d['rule'];
    }
    $splitChoices = [];
    foreach ($t['split_tags'] as $s) {
        $splitChoices[$find($s['row']).'|'.$s['tag']][] = $s;
    }
    $ruleHits = [];
    foreach ($t['rules_added'] as $rule) {
        $tag = $rule['set']['tag'];
        $text = $rule['when']['text'];
        $ruleHits[$rule['order']] = 0;
        foreach ($txns as $k => $x) {
            if ($x['bank'] === null || $x['source'] === 'invest') {
                continue;
            }
            $hit = $rule['when']['op'] === 'contains' ? str_contains($x['bank'], $text) : str_starts_with($x['bank'], $text);
            if (! $hit) {
                continue;
            }
            $ruleHits[$rule['order']]++;
            if (isset($dismissed[$k.'|'.$tag])) {
                continue;
            }
            if ($x['split'] !== null) {
                foreach ($splitChoices[$k.'|'.$tag] ?? throw new RuntimeException('A rule reached a split transaction with no choice of lines: '.$k) as $s) {
                    $link($k, $s['line'], $tag, $s['set_by']);
                }

                continue;
            }
            $link($k, null, $tag, 'rule', $rule['order']);
        }
    }

    foreach ($t['by_hand'] as $h) {
        $link($find($h['row']), null, $h['tag'], 'you');
    }

    foreach ($t['moved'] as $m) {
        $id = $find($m['row']).'|-|'.$m['tag'];
        $check('moved item '.$m['row']['date'].' carries its tag', isset($links[$id]));
        $links[$id]['moved_to'] = $m['to_year'];
        $links[$id]['reason'] = $m['reason'];
    }

    // Each link's item, amount and tax year.
    $items = [];
    foreach ($links as $id => $l) {
        $x = $txns[$l['txn']];
        $line = $l['line'] !== null ? $x['split'][$l['line'] - 1] : null;
        $items[$id] = [
            'id' => $id,
            'item' => $l['txn'].($l['line'] !== null ? ' line '.$l['line'] : ''),
            'date' => $x['date'],
            'tax_year' => $l['moved_to'] ?? substr($x['date'], 0, 4),
            'moved_from' => $l['moved_to'] !== null ? substr($x['date'], 0, 4) : null,
            'reason' => $l['reason'],
            'account' => $x['account'],
            'account_name' => $accountNames[$x['account']],
            'payee' => $x['payee'],
            'bank' => $x['bank'],
            'category' => $line['category'] ?? $x['category'],
            'line_memo' => $line['memo'] ?? null,
            'tag' => $l['tag'],
            'tag_name' => $tags[$l['tag']]['name'],
            'purpose' => $tags[$l['tag']]['purpose'],
            'amount' => $line['amount'] ?? $x['amount'],
            'set_by' => $l['set_by'],
            'rule' => $l['rule'],
        ];
    }
    uasort($items, static fn (array $a, array $b): int => [$tags[$a['tag']]['position'], $a['date'], $a['account'], $a['item']] <=> [$tags[$b['tag']]['position'], $b['date'], $b['account'], $b['item']]);

    $check('no transfer is tagged', true); // transfers are not in $txns at all (year.json "transfers" and October's are read nowhere above)
    $check('no tag on a split transaction as a whole, a trade leg or twice on one item', true); // $link() throws otherwise

    $inYear = static fn (string $y): array => array_values(array_filter($items, static fn (array $i): bool => $i['tax_year'] === $y));
    $byTag = static function (array $list) use ($tags): array {
        $out = [];
        foreach ($tags as $k => $tag) {
            $rows = array_values(array_filter($list, static fn (array $i): bool => $i['tag'] === $k));
            $out[$k] = ['name' => $tag['name'], 'purpose' => $tag['purpose'], 'count' => count($rows), 'total' => -array_sum(array_column($rows, 'amount'))];
        }

        return $out;
    };
    $years = [];
    foreach (['2025', '2026', '2027'] as $y) {
        $years[$y] = $byTag($inYear($y));
    }

    $items2026 = $inYear($taxYear);
    $setByCount = [];
    foreach ($items2026 as $i) {
        $setByCount[$i['tag']][$i['set_by']] = ($setByCount[$i['tag']][$i['set_by']] ?? 0) + 1;
    }

    // ---------- medical (T8) ----------
    $medical = array_values(array_filter($items2026, static fn (array $i): bool => $i['purpose'] === 'medical'));
    $byPayee = static function (array $rows, string $field = 'payee'): array {
        $out = [];
        foreach ($rows as $r) {
            $out[$r[$field]] ??= ['count' => 0, 'total' => 0];
            $out[$r[$field]]['count']++;
            $out[$r[$field]]['total'] -= $r['amount'];
        }
        ksort($out);

        return $out;
    };
    $medicalTotal = -array_sum(array_column($medical, 'amount'));
    $medicalByAccount = $byPayee($medical, 'account_name');
    $medicalByPayee = $byPayee($medical);
    $refunds = array_values(array_filter($medical, static fn (array $r): bool => $r['amount'] > 0));
    $check('medical by account adds up to the medical total', array_sum(array_column($medicalByAccount, 'total')) === $medicalTotal);
    $check('medical by payee adds up to the medical total', array_sum(array_column($medicalByPayee, 'total')) === $medicalTotal);

    // ---------- charitable (T8) ----------
    $docLinks = ['rows' => [], 'manual' => [], 'tags' => []];
    foreach ($t['documents'] as $d) {
        foreach ($d['links'] as $l) {
            if (isset($l['row'])) {
                $docLinks['rows'][$find($l['row'])][] = $d['id'];
            } elseif (isset($l['manual_item'])) {
                $docLinks['manual'][$l['manual_item']][] = $d['id'];
            } else {
                $docLinks['tags'][$l['tag']][] = $d['id'];
            }
        }
    }
    $charMoney = array_values(array_filter($items2026, static fn (array $i): bool => $i['purpose'] === 'charitable'));
    foreach ($charMoney as &$c) {
        $c['documents'] = $docLinks['rows'][explode(' ', $c['item'])[0]] ?? [];
        $c['mark'] = $c['documents'] === [] ? 'No document in the vault' : null;
    }
    unset($c);
    $charManual = array_values(array_filter($t['manual_items'], static fn (array $m): bool => $m['tax_year'] === $taxYear && $tags[$m['tag']]['purpose'] === 'charitable'));
    $moneyGiven = -array_sum(array_column($charMoney, 'amount'));
    $notInMoney = array_sum(array_column($charManual, 'value'));
    $charByRecipient = [];
    foreach ($charMoney as $c) {
        $charByRecipient[$c['payee']] = ($charByRecipient[$c['payee']] ?? 0) - $c['amount'];
    }
    foreach ($charManual as $m) {
        $charByRecipient[$m['recipient']] = ($charByRecipient[$m['recipient']] ?? 0) + $m['value'];
    }
    ksort($charByRecipient);
    $check('charitable by recipient adds up to money given and the value stated', array_sum($charByRecipient) === $moneyGiven + $notInMoney);

    // ---------- payments and withholding (T6, T7) ----------
    $payments = [];
    foreach ($t['payments'] as $p) {
        $row = null;
        foreach ($t['new_rows'] as $r) {
            if ($r['id'] === $p['row']) {
                $row = $r;
            }
        }
        $check('payment '.$p['id'].': its amount equals the money out of its transaction', $row !== null && -$row['amount'] === $p['amount'] && $row['date'] === $p['paid_on']);
        $payments[] = $p + ['paid_from' => $accountNames[$row['account']], 'paid_in_year' => substr($p['paid_on'], 0, 4)];
    }
    $payments2026 = array_values(array_filter($payments, static fn (array $p): bool => $p['tax_year'] === $taxYear));
    usort($payments2026, static fn (array $a, array $b): int => $a['paid_on'] <=> $b['paid_on']);
    $paidTotal = array_sum(array_column($payments2026, 'amount'));
    $paidIn2026 = array_sum(array_column(array_filter($payments2026, static fn (array $p): bool => $p['paid_in_year'] === $taxYear), 'amount'));
    $paidLater = $paidTotal - $paidIn2026;
    $target = array_values(array_filter($t['targets'], static fn (array $x): bool => $x['tax_year'] === $taxYear && $x['paid_to'] === 'Federal'))[0];
    $withheldFed = $years[$taxYear]['wfed']['total'];
    $withheldState = $years[$taxYear]['wstate']['total'];
    $estTagTotal = $years[$taxYear]['estfed']['total'];
    $check('the Estimated payment tag (with the January payment moved to 2026) agrees with the payments for 2026', $estTagTotal === $paidTotal);
    $check('the January 14, 2027 payment is moved: nothing of the Estimated payment tag counts in 2027', $years['2027']['estfed']['count'] === 0);
    $check('the gala gift charged January 2, 2027 is moved: nothing charitable counts in 2027', $years['2027']['char']['count'] === 0);
    $check('the library gift of December 8, 2025 counts in 2025, by its date', $years['2025']['char']['count'] === 1 && $years['2025']['char']['total'] === 5000);
    $check('no Social Security, Medicare or before-tax premium line carries a tag', count(array_filter($items, static fn (array $i): bool => in_array($i['category'], ['Taxes › Payroll taxes', 'Bills › Insurance'], true))) === 0 && count($untaggedLines) === 26 * 3);
    $check('withholding is only the tagged income-tax lines: by month it adds up to federal plus state', array_sum($withholdingByMonth) === $withheldFed + $withheldState);
    $gross = 0;
    foreach ($txns as $x) {
        if ($x['split'] !== null && substr($x['date'], 0, 4) === $taxYear) {
            foreach ($x['split'] as $l) {
                if ($l['category'] === 'Income › Paycheck') {
                    $gross += $l['amount'];
                }
            }
        }
    }

    // ---------- gains (T9) ----------
    $types = [];
    foreach ($invest['securities'] as $s) {
        $types[$s['symbol']] = $s['type'];
    }
    $pieces = array_values(array_filter($investExpected['sale_pieces'], static fn (array $p): bool => substr($p['sold'], 0, 4) === $taxYear));
    $gainRows = ['short' => [], 'long' => [], 'left_out' => []];
    foreach ($pieces as $p) {
        $row = $p + ['account_name' => $accountNames[$p['account']], 'crypto' => $types[$p['symbol']] === 'crypto'];
        if ($p['basis_missing'] || $p['tax_advantaged']) {
            $row['left_out_because'] = $p['basis_missing'] ? 'Basis missing' : 'Tax-advantaged account';
            $gainRows['left_out'][] = $row;
        } else {
            $gainRows[$p['term']][] = $row;
        }
    }
    $gainTotals = [];
    foreach (['short', 'long'] as $term) {
        $gainTotals[$term] = ['proceeds' => array_sum(array_column($gainRows[$term], 'proceeds')), 'basis' => array_sum(array_column($gainRows[$term], 'basis')), 'gain' => array_sum(array_column($gainRows[$term], 'gain')), 'pieces' => count($gainRows[$term])];
        $check('gains '.$term.' term equal 0.5\'s summary for 2026', $gainTotals[$term] === $investExpected['summaries'][$taxYear][$term]);
    }
    $check('the left-out pieces are 0.5\'s counts', count(array_filter($gainRows['left_out'], static fn (array $r): bool => $r['basis_missing'])) === $investExpected['summaries'][$taxYear]['left_out_basis_missing'] && count(array_filter($gainRows['left_out'], static fn (array $r): bool => $r['tax_advantaged'])) === $investExpected['summaries'][$taxYear]['left_out_tax_advantaged']);

    // ---------- money in by category (T10) ----------
    $incomeRows = [];
    foreach ($txns as $k => $x) {
        if (substr($x['date'], 0, 4) !== $taxYear || $x['trade_leg']) {
            continue;
        }
        $parts = $x['split'] !== null ? array_map(static fn (array $l, int $n): array => ['category' => $l['category'], 'amount' => $l['amount'], 'line' => $n + 1], $x['split'], array_keys($x['split'])) : [['category' => $x['category'], 'amount' => $x['amount'], 'line' => null]];
        foreach ($parts as $part) {
            $isIncome = $part['category'] !== null && str_starts_with($part['category'], 'Income › ');
            $noCategoryIn = $part['category'] === null && $part['amount'] > 0;
            if ($isIncome || $noCategoryIn) {
                $incomeRows[] = ['item' => $k.($part['line'] !== null ? ' line '.$part['line'] : ''), 'date' => $x['date'], 'account' => $x['account'], 'account_name' => $accountNames[$x['account']], 'payee' => $x['payee'], 'category' => $part['category'] ?? 'No category', 'amount' => $part['amount']];
            }
        }
    }
    usort($incomeRows, static fn (array $a, array $b): int => [$a['category'], $a['date'], $a['account'], $a['item']] <=> [$b['category'], $b['date'], $b['account'], $b['item']]);
    $incomeByCategory = [];
    foreach ($incomeRows as $r) {
        $incomeByCategory[$r['category']] ??= ['count' => 0, 'total' => 0];
        $incomeByCategory[$r['category']]['count']++;
        $incomeByCategory[$r['category']]['total'] += $r['amount'];
    }
    $incomeTotal = array_sum(array_column($incomeRows, 'amount'));
    $check('Income › Paycheck is the gross pay of the 26 split paychecks', $incomeByCategory['Income › Paycheck']['total'] === $gross);
    $check('the tax refund stays money in, untagged, under Income › Other income', count(array_filter($items, static fn (array $i): bool => $i['bank'] === 'IRS TREAS 310 TAX REF')) === 0 && count(array_filter($incomeRows, static fn (array $r): bool => $r['payee'] === 'IRS Treas 310 Tax Ref' && $r['category'] === 'Income › Other income' && $r['amount'] === 124000)) === 1);

    // ---------- the package (T11) ----------
    $ref = static function (array $rows, string $prefix): array {
        $out = [];
        foreach (array_values($rows) as $n => $r) {
            $out[] = ['ref' => $prefix.'-'.($n + 1)] + $r;
        }

        return $out;
    };
    $byDate = static function (array $rows): array {
        usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['account'], $a['item']] <=> [$b['date'], $b['account'], $b['item']]);

        return $rows;
    };
    $out = static fn (array $rows): array => array_map(static fn (array $r): array => array_merge($r, ['amount' => -$r['amount'], 'recorded_amount' => $r['amount']]), $rows);
    $csv = [
        'tags.csv' => $ref($out(array_values($items2026)), 'TAG'),
        'charitable.csv' => array_merge($ref($out($byDate($charMoney)), 'CHR'), $ref(array_map(static fn (array $m): array => ['item' => $m['id'], 'date' => $m['date'], 'payee' => $m['recipient'], 'description' => $m['description'], 'value' => $m['value'], 'amount' => $m['value'], 'recorded_amount' => null, 'documents' => $docLinks['manual'][$m['id']] ?? []], $charManual), 'CHV')),
        'medical.csv' => $ref($out($byDate($medical)), 'MED'),
        'payments.csv' => array_merge(
            $ref(array_map(static fn (array $p): array => ['item' => $p['id'], 'date' => $p['paid_on']] + $p + ['recorded_amount' => -$p['amount']], $payments2026), 'PAY'),
            $ref($out($byDate(array_values(array_filter($items2026, static fn (array $i): bool => $i['tag'] === 'wfed')))), 'WHF'),
            $ref($out($byDate(array_values(array_filter($items2026, static fn (array $i): bool => $i['tag'] === 'wstate')))), 'WHS'),
        ),
        'gains.csv' => array_merge($ref($gainRows['short'], 'GNS'), $ref($gainRows['long'], 'GNL'), $ref($gainRows['left_out'], 'GNX')),
        'income-by-category.csv' => $ref(array_map(static fn (array $r): array => $r + ['recorded_amount' => $r['amount']], $incomeRows), 'INC'),
    ];
    $sumRef = static function (string $file, string $prefix, string $field) use (&$csv): int {
        $sum = 0;
        foreach ($csv[$file] as $r) {
            if (str_starts_with($r['ref'], $prefix.'-')) {
                $sum += $r[$field];
            }
        }

        return $sum;
    };
    $pdf = [
        'tags' => array_map(static fn (array $x): array => ['count' => $x['count'], 'total' => $x['total']], $years[$taxYear]),
        'charitable' => ['money_given' => $sumRef('charitable.csv', 'CHR', 'amount'), 'not_in_money' => $sumRef('charitable.csv', 'CHV', 'amount')],
        'medical' => ['total' => $sumRef('medical.csv', 'MED', 'amount')],
        'payments' => ['estimated' => $sumRef('payments.csv', 'PAY', 'amount'), 'withheld_federal' => $sumRef('payments.csv', 'WHF', 'amount'), 'withheld_state' => $sumRef('payments.csv', 'WHS', 'amount')],
        'gains' => ['short' => $sumRef('gains.csv', 'GNS', 'gain'), 'long' => $sumRef('gains.csv', 'GNL', 'gain')],
        'income' => ['total' => $sumRef('income-by-category.csv', 'INC', 'amount')],
    ];
    $check('PDF: charitable money given is the sum of its CHR rows', $pdf['charitable']['money_given'] === $moneyGiven);
    $check('PDF: the value stated is the sum of its CHV rows', $pdf['charitable']['not_in_money'] === $notInMoney);
    $check('PDF: medical is the sum of its MED rows', $pdf['medical']['total'] === $medicalTotal);
    $check('PDF: estimated payments are the sum of the PAY rows', $pdf['payments']['estimated'] === $paidTotal);
    $check('PDF: withholding is the sum of the WHF and WHS rows', $pdf['payments']['withheld_federal'] === $withheldFed && $pdf['payments']['withheld_state'] === $withheldState);
    $check('PDF: gains are the sums of the GNS and GNL rows', $pdf['gains']['short'] === $gainTotals['short']['gain'] && $pdf['gains']['long'] === $gainTotals['long']['gain']);
    $check('PDF: money in is the sum of the INC rows', $pdf['income']['total'] === $incomeTotal);
    $check('tags.csv adds up to every tag\'s total', array_sum(array_column($csv['tags.csv'], 'amount')) === array_sum(array_column($years[$taxYear], 'total')));
    $check('every money CSV row\'s amount is minus its recorded amount, or the payment, value or money in itself', count(array_filter(array_merge($csv['tags.csv'], $csv['medical.csv'], $csv['charitable.csv'], $csv['payments.csv']), static fn (array $r): bool => $r['recorded_amount'] !== null && $r['amount'] !== -$r['recorded_amount'])) === 0);

    // ---------- the vault ----------
    $bytes = $makeDocuments($t['documents']);
    $vault = [];
    foreach ($t['documents'] as $d) {
        $b = $bytes[$d['id']];
        $vault[] = ['id' => $d['id'], 'tax_year' => $d['tax_year'], 'title' => $d['title'], 'kind' => $d['kind'], 'from' => $d['from'], 'received_on' => $d['received_on'], 'size' => strlen($b), 'sha256' => hash('sha256', $b)];
        $check('document '.$d['id'].' is a PDF that says it is synthetic', str_starts_with($b, '%PDF-1.4') && str_ends_with($b, "%%EOF\n") && str_contains($b, 'SYNTHETIC TEST DOCUMENT'));
    }
    $check('one document of each kind but Other', array_column($vault, 'kind') === array_slice($t['document_kinds'], 0, 5));

    $manifestFiles = $t['package']['files'];
    $withDocuments = array_merge(array_slice($manifestFiles, 0, -1), array_map(static fn (array $v): string => 'documents/'.$v['id'].'.pdf', $vault), ['manifest.json']);

    $money = static fn (int $c): string => ($c < 0 ? '-' : '').intdiv(abs($c), 100).'.'.str_pad((string) (abs($c) % 100), 2, '0', STR_PAD_LEFT);

    return [
        'about' => 'Worked out by tests/Support/HouseholdTax/expectations.php from tax.json, with the household\'s rows from ../HouseholdYear/year.json, ../HouseholdRows.php and 0.5\'s cash rows and sale pieces (../HouseholdInvest/expected.json), without Keep\'s code. Cents. Items and recorded_amount keep Keep\'s sign (money out is minus); every Taxes figure (tag totals, medical, given, withheld, paid) is a positive amount of what it names, and a refund lowers it (T2). On the 0.6 plan\'s recommendations (PROPOSED, not approved).',
        'today' => $t['today'],
        'tax_year' => $taxYear,
        'year_picker' => ['2027', '2026', '2025'],
        'headline' => [
            'medical_total' => $medicalTotal,
            'medical_by_account' => array_map(static fn (array $x): int => $x['total'], $medicalByAccount),
            'charitable_money_given' => $moneyGiven,
            'charitable_not_in_money' => $notInMoney,
            'charitable_total' => $moneyGiven + $notInMoney,
            'withheld_federal' => $withheldFed,
            'withheld_state' => $withheldState,
            'estimated_federal' => $paidTotal,
            'estimated_paid_in_2026' => $paidIn2026,
            'estimated_paid_in_2027_for_2026' => $paidLater,
            'target_federal' => $target['amount'],
            'difference_federal' => $paidTotal - $target['amount'],
            'gains_short' => $gainTotals['short'],
            'gains_long' => $gainTotals['long'],
            'gains_left_out' => count($gainRows['left_out']),
            'money_in_total' => $incomeTotal,
            'gross_pay' => $gross,
        ],
        'as_text' => [
            'medical_total' => $money($medicalTotal),
            'charitable_total' => $money($moneyGiven + $notInMoney),
            'withheld_federal' => $money($withheldFed),
            'withheld_state' => $money($withheldState),
            'estimated_federal' => $money($paidTotal),
            'difference_federal' => $money($paidTotal - $target['amount']),
            'gains_short' => $money($gainTotals['short']['gain']),
            'gains_long' => $money($gainTotals['long']['gain']),
            'money_in_total' => $money($incomeTotal),
        ],
        'tags_by_year' => $years,
        'set_by_2026' => $setByCount,
        'rule_hits' => $ruleHits,
        'items_2026' => array_values($items2026),
        'moved' => array_values(array_filter($items, static fn (array $i): bool => $i['moved_from'] !== null)),
        'medical' => ['total' => $medicalTotal, 'by_account' => $medicalByAccount, 'by_payee' => $medicalByPayee, 'refunds' => $refunds, 'rows' => count($medical)],
        'charitable' => ['money_given' => $moneyGiven, 'not_in_money' => $notInMoney, 'by_recipient' => $charByRecipient, 'money_rows' => $charMoney, 'manual_items' => $charManual],
        'payments' => ['rows' => $payments2026, 'total' => $paidTotal, 'paid_in_2026' => $paidIn2026, 'paid_later' => $paidLater, 'target' => $target, 'difference' => $paidTotal - $target['amount']],
        'withholding' => ['federal' => $withheldFed, 'state' => $withheldState, 'paychecks' => $paychecks, 'by_month' => $withholdingByMonth, 'gross_pay' => $gross],
        'gains' => ['totals' => $gainTotals, 'rows' => $gainRows],
        'income_by_category' => ['by_category' => $incomeByCategory, 'total' => $incomeTotal, 'rows' => count($incomeRows)],
        'spending_changes' => [
            'about' => 'In 0.6\'s tests only. Each 2026 month\'s money in and money out both rise by everything taken from that month\'s gross pay (income tax withheld, Social Security, Medicare and the before-tax premium: the paychecks are split; their deposits are unchanged), and October 25, 2026 to January 14, 2027 gain the new rows.',
            'deductions_by_month' => $deductionsByMonth,
            'new_rows_by_month' => (static function () use ($t): array {
                $out = [];
                foreach ($t['new_rows'] as $r) {
                    $ym = substr($r['date'], 0, 7);
                    $out[$ym] ??= ['in' => 0, 'out' => 0, 'rows' => 0];
                    $out[$ym][$r['amount'] > 0 ? 'in' : 'out'] += $r['amount'];
                    $out[$ym]['rows']++;
                }

                return $out;
            })(),
        ],
        'vault' => $vault,
        'package' => [
            'csv_rows' => array_map('count', $csv),
            'pdf' => $pdf,
            'pdf_pages' => $t['package']['pdf_pages'],
            'sign_rule' => $t['package']['sign_rule'],
            'manifest_files' => $manifestFiles,
            'manifest_files_with_documents' => $withDocuments,
            'csv' => $csv,
        ],
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($tax, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($tax['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($tax['checks']['failed'])." cross-checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo "PASS: expected.json is current.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target."\n";
}

return $tax;
