<?php

/*
 * The Moreno household's investments, worked out by hand: Keep 0.5's expected
 * figures for lots, sale pieces, the capital-gains summaries, unrealized gains,
 * net worth with investments and the importers' sample files
 * (KEEP_0.5_PLAN.md, "Fixture additions (Y20)", with the rules as amended on
 * December 13, 2026, and Tony's decisions of the same day: value rounded once
 * per holding; one interest payment, a reverse split with cash in lieu and a
 * symbol change added).
 *
 * Like the earlier expectations scripts, this one uses none of Keep's classes
 * and no framework. It reads invest.json beside it (the extension) and its
 * sample files in samples/, and, for the household's other accounts, the
 * figures the earlier scripts worked out: ../HouseholdYear/expected.json (each
 * account's balance at each month end, October's money in and out and its
 * budget) and ../HouseholdPlan/expected.json (the balances on October 24,
 * with 0.4's two new debts). It reads ../HouseholdYear/year.json,
 * ../HouseholdRows.php and ../HouseholdPlan/plan.json only to check that
 * nothing in them is dated between October 24 and 31, 2026, so October 24's
 * balances are October 31's too, and to work out October's money in and out
 * again from the rows.
 *
 * All quantity and price arithmetic is exact, in whole units of the last
 * decimal place, with PHP's bcmath (no floating point anywhere); money is whole
 * cents. Run it after changing invest.json or a sample file:
 *
 *     php tests/Support/HouseholdInvest/expectations.php          writes expected.json
 *     php tests/Support/HouseholdInvest/expectations.php --check  fails if expected.json is stale
 *
 * Required from PHP, it returns the figures as an array. Only 0.5's tests use
 * it; the year, October and the 0.4 extension are unchanged by it.
 *
 * The working is visible in WORKED.md beside this script, which also records a
 * second, independent working of a sample of the figures.
 *
 * The rules (the plan's sections C to H and decisions Y4 to Y9, as amended):
 *
 * - I1 Quantities are exact decimals at the security's scale (6 for shares
 *   and funds, 8 for BTC, 18 for ETH); prices have up to 12 places.
 * - I2 halfUp(n, d): n / d rounded half up, away from zero, to a whole cent.
 *   Every money figure from a quantity is rounded once, at the end.
 * - I3 A buy's basis = what was paid + its fee. A sale's net proceeds =
 *   proceeds - fee. A reinvested dividend's basis = the amount. A received
 *   coin's basis = its value when received. Coin for coin: a sale of the coin
 *   given at the dollar value less any fee, and a buy of the coin got at the
 *   dollar value.
 * - I4 Part of a lot: its basis = halfUp(lot's open basis x quantity / lot's
 *   open quantity); the lot keeps the rest. A whole lot takes all its basis.
 * - I5 A sale across lots: net proceeds shared by quantity, in the order the
 *   lots are used, each half up, the last piece taking the remainder.
 * - I6 First in, first out: lots by acquired date, then by the order they were
 *   made. Chosen lots: the picks, in the order given.
 * - I7 Average cost (the brokerage's fund): the account's lots of the fund
 *   share one pool. A sale's basis = halfUp(pool basis x quantity sold / pool
 *   quantity); the pool keeps the rest. The shares sold are the oldest first
 *   (for the term and the pieces); the sale's basis is shared across its pieces
 *   like proceeds (I5). Each open lot shows the pool's basis shared by
 *   quantity, half up, oldest first, the newest taking the remainder.
 * - I8 A split (or a reverse split, new < old): every open lot's quantity x
 *   new / old, exact at the scale (a fraction below the scale would be dropped
 *   and listed); basis and dates unchanged.
 * - I8a Cash in lieu: a sale of the fraction at the cash paid, taken from the
 *   lots first in, first out (the earliest lot first; Keep's documented choice,
 *   as no source says which lot it comes from); its basis by I4, its term from
 *   that lot's date. The cash is a trade leg.
 * - I8b A symbol change: the security's symbol, and its name if given, change
 *   on the date; lots, basis and dates are untouched, and earlier activity
 *   stays with the security. The fixture names a security by its first symbol;
 *   a figure "shown as" gives the symbol on its date.
 * - I9 A transfer between your own accounts: the quantity sent is taken from
 *   the sending lots first in, first out, the network fee first (from the
 *   earliest lot). The fee is a small sale at the fee's dollar value (a sale
 *   piece, I4 and I5); the rest moves with its dates and basis (I4 for a part).
 *   Nothing is added to the basis of what arrives. A pair is worked out at its
 *   first half; the arriving quantity must equal the peer's.
 * - I10 The term: long when the sale date is later than the one-year
 *   anniversary of the acquisition; the anniversary of a month's last day is
 *   the last day of that month a year later (February 28, 2023 runs to
 *   February 29, 2024); otherwise the same day and month a year later.
 *   Pending the preparer's confirmation (Rev. Rul. 66-7).
 * - I11 Value on a date: the whole holding's quantity x the latest price on or
 *   before it, rounded once, half up, to the cent (Tony, December 13: once per
 *   holding, not per lot). A holding's unrealized gain = its value - the sum of
 *   its open lots' basis. Never priced: the open basis, "at cost (no price)",
 *   gain $0.00; basis missing and never priced: $0.00.
 * - I12 Cash: a buy is money out (cost + fee), a sale money in (proceeds -
 *   fee); both are trade legs, left out of spending and money in and out. A
 *   dividend is money in, Income > Dividends; a reinvested dividend is money in
 *   (Income > Dividends) and out (a trade leg) the same day. A stand-alone fee
 *   is spending in its category. Interest is money in, Income > Interest. Cash
 *   in lieu is money in, a trade leg. Trades, received coins, transfers, splits
 *   and symbol changes move no cash.
 * - I13 The summary for a year: sale pieces dated in it, short and long
 *   totals of proceeds, basis and gain; tax-advantaged accounts and "basis
 *   missing" pieces left out and counted; received coins listed apart, not
 *   income in Keep's totals.
 * - I14 The order on one day: splits, symbol changes, transfers in, opening
 *   positions, buys, reinvestments, received, trades, sells, cash in lieu,
 *   transfers out; then the rest; then the order in invest.json.
 */

$invest = (static function (): array {
    $here = __DIR__;
    $readJson = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $p = $readJson($here.'/invest.json');
    $yearExpected = $readJson($here.'/../HouseholdYear/expected.json');
    $planExpected = $readJson($here.'/../HouseholdPlan/expected.json');
    $year = $readJson($here.'/../HouseholdYear/year.json');
    $plan04 = $readJson($here.'/../HouseholdPlan/plan.json');
    $october = require $here.'/../HouseholdRows.php';

    $checks = [];
    $check = static function (string $what, bool $ok) use (&$checks): void {
        $checks[] = ['what' => $what, 'ok' => $ok];
    };

    // ---------- exact numbers (I1, I2) ----------
    $pow10 = static fn (int $n): string => '1'.str_repeat('0', $n);
    // A plain decimal to whole units of its scale's last place ("0.05", 8 -> "5000000").
    $units = static function (string $q, int $scale): string {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $q, $m)) {
            throw new RuntimeException('Not a plain decimal: '.$q);
        }
        $frac = $m[3] ?? '';
        if (strlen(rtrim($frac, '0')) > $scale) {
            throw new RuntimeException("More than $scale places: $q");
        }
        $digits = ltrim($m[2].str_pad(substr($frac, 0, $scale), $scale, '0'), '0');
        $digits = $digits === '' ? '0' : $digits;

        return ($m[1] === '-' && $digits !== '0' ? '-' : '').$digits;
    };
    // Whole units back to a plain decimal with exactly $scale places.
    $fmt = static function (string $u, int $scale): string {
        $neg = str_starts_with($u, '-');
        $a = str_pad(ltrim($u, '-'), $scale + 1, '0', STR_PAD_LEFT);
        $s = $scale === 0 ? $a : substr($a, 0, -$scale).'.'.substr($a, -$scale);

        return ($neg ? '-' : '').$s;
    };
    $halfUp = static function (string $n, string $d): string {
        $neg = str_starts_with($n, '-');
        $q = bcdiv(bcadd(bcmul('2', ltrim($n, '-'), 0), $d, 0), bcmul('2', $d, 0), 0);

        return $neg && $q !== '0' ? '-'.$q : $q;
    };
    $cmp = static fn (string $a, string $b): int => bccomp($a, $b, 0);
    $i = static fn (string $n): int => (int) $n;

    // ---------- dates (I10) ----------
    $utc = new DateTimeZone('UTC');
    $daysIn = static fn (int $y, int $m): int => (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), $utc))->format('t');
    $anniversary = static function (string $acquired) use ($daysIn): string {
        [$y, $m, $d] = array_map('intval', explode('-', $acquired));
        if ($d === $daysIn($y, $m)) {
            return sprintf('%04d-%02d-%02d', $y + 1, $m, $daysIn($y + 1, $m));
        }

        return sprintf('%04d-%02d-%02d', $y + 1, $m, $d);
    };
    $term = static fn (string $acquired, string $sold): string => $sold > $anniversary($acquired) ? 'long' : 'short';
    $monthEnd = static fn (string $ym): string => sprintf('%s-%02d', $ym, $daysIn((int) substr($ym, 0, 4), (int) substr($ym, 5, 2)));

    // The holding-period cases for the unit test (month ends and leap days).
    $termCases = [];
    foreach ([
        ['2023-02-28', '2024-02-29'], ['2023-02-28', '2024-03-01'],
        ['2024-02-29', '2025-02-28'], ['2024-02-29', '2025-03-01'],
        ['2024-01-31', '2025-01-31'], ['2024-01-31', '2025-02-01'],
        ['2025-03-10', '2026-03-10'], ['2025-03-10', '2026-03-11'],
        ['2025-04-30', '2026-04-30'], ['2025-04-30', '2026-05-01'],
        ['2027-02-28', '2028-02-29'], ['2027-02-28', '2028-03-01'],
    ] as [$a, $s]) {
        $termCases[] = ['acquired' => $a, 'sold' => $s, 'anniversary' => $anniversary($a), 'term' => $term($a, $s)];
    }
    $check('Pub. 550 example: bought January 31, 2024, sold January 29, 2025 is short; February 6, 2025 is long', $term('2024-01-31', '2025-01-29') === 'short' && $term('2024-01-31', '2025-02-06') === 'long');
    $check('February 28, 2023 runs to February 29, 2024 (long from March 1)', $anniversary('2023-02-28') === '2024-02-29');

    // ---------- securities, accounts, prices ----------
    $sec = [];
    foreach ($p['securities'] as $s) {
        $sec[$s['symbol']] = $s;
    }
    $accounts = [];
    foreach ($p['new_accounts'] as $a) {
        $accounts[$a['key']] = $a;
    }
    foreach ($p['changed_accounts'] as $a) {
        $accounts[$a['key']] = $a + ['opening_cash' => 0];
    }
    // I8b: each security's symbol and name from a date (the fixture's key is its first symbol).
    $symbolHistory = [];
    foreach ($p['securities'] as $s) {
        $symbolHistory[$s['symbol']] = [['from' => null, 'symbol' => $s['symbol'], 'name' => $s['name']]];
    }
    foreach ($p['activities'] as $a) {
        if ($a['kind'] === 'symbol_change') {
            $last = end($symbolHistory[$a['symbol']]);
            $symbolHistory[$a['symbol']][] = ['from' => $a['date'], 'symbol' => $a['new_symbol'], 'name' => $a['new_name'] ?? $last['name']];
        }
    }
    $shownAs = static function (string $key, string $date) use (&$symbolHistory): array {
        $found = $symbolHistory[$key][0];
        foreach ($symbolHistory[$key] as $h) {
            if ($h['from'] === null || $h['from'] <= $date) {
                $found = $h;
            }
        }

        return ['symbol' => $found['symbol'], 'name' => $found['name']];
    };
    // A symbol as a file gives it on a date, back to the fixture's key.
    $keyFor = static function (string $shown, string $date) use (&$symbolHistory, $shownAs): ?string {
        foreach (array_keys($symbolHistory) as $key) {
            if ($shownAs($key, $date)['symbol'] === $shown) {
                return $key;
            }
        }

        return null;
    };
    $method = [];
    foreach ($p['methods'] as $m) {
        $method[$m['account'].'|'.$m['symbol']] = $m['method'];
    }
    $readCsv = static function (string $path): array {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', (string) file_get_contents($path))), static fn (string $l): bool => $l !== ''));
        $head = str_getcsv(array_shift($lines), ',', '"', '');
        $rows = [];
        foreach ($lines as $n => $l) {
            $rows[] = ['line' => $n + 2] + array_combine($head, str_getcsv($l, ',', '"', ''));
        }

        return $rows;
    };
    $priceRows = $readCsv($here.'/'.$p['prices_file']);
    $prices = [];
    $unknownPriceRows = [];
    foreach ($priceRows as $r) {
        if (! isset($sec[$r['Symbol']])) {
            $unknownPriceRows[] = ['line' => $r['line'], 'date' => $r['Date'], 'symbol' => $r['Symbol'], 'price' => $r['Price']];

            continue;
        }
        $prices[$r['Symbol']][$r['Date']] = $units($r['Price'], 12);
    }
    foreach ($prices as &$byDate) {
        ksort($byDate);
    }
    unset($byDate);
    $priceOn = static function (string $sym, string $date) use (&$prices): ?array {
        $found = null;
        foreach ($prices[$sym] ?? [] as $d => $u) {
            if ($d <= $date) {
                $found = ['date' => $d, 'units' => $u];
            }
        }

        return $found;
    };
    $valueOf = static fn (string $qtyUnits, int $scale, string $priceUnits): string => $halfUp(bcmul($qtyUnits, $priceUnits, 0), $pow10($scale + 10));

    // ---------- the replay ----------
    $rank = ['split' => 0, 'symbol_change' => 1, 'transfer_in' => 2, 'opening' => 3, 'buy' => 4, 'reinvested_dividend' => 5, 'received' => 6, 'trade' => 7, 'sell' => 8, 'cash_in_lieu' => 9, 'transfer_out' => 10];
    $acts = $p['activities'];
    foreach ($acts as $n => &$a) {
        $a['_n'] = $n;
    }
    unset($a);
    usort($acts, static fn (array $x, array $y): int => [$x['date'], $rank[$x['kind']] ?? 11, $x['_n']] <=> [$y['date'], $rank[$y['kind']] ?? 11, $y['_n']]);
    $byId = [];
    foreach ($acts as $a) {
        $byId[$a['id']] = $a;
    }

    $holdings = []; // "acct|SYM" => ['lots' => [...], 'pool' => basis or null]
    $cash = [];     // acct => list of cash rows
    $pieces = [];
    $received = [];
    $steps = [];
    $dropped = [];
    $seq = 0;

    $key = static fn (string $acct, string $sym): string => $acct.'|'.$sym;
    $isAverage = static fn (string $k): bool => ($method[$k] ?? 'fifo') === 'average';
    $sortLots = static function (array &$lots): void {
        usort($lots, static fn (array $x, array $y): int => [$x['acquired'], $x['seq']] <=> [$y['acquired'], $y['seq']]);
    };
    // I7: share an average-cost pool's basis across its open lots.
    $reallocate = static function (string $k) use (&$holdings, $halfUp, $isAverage): void {
        if (! $isAverage($k)) {
            return;
        }
        $h = &$holdings[$k];
        $total = '0';
        foreach ($h['lots'] as $l) {
            $total = bcadd($total, $l['qty'], 0);
        }
        $left = $h['pool'];
        $n = count($h['lots']);
        foreach ($h['lots'] as $j => &$l) {
            $l['basis'] = $j === $n - 1 ? $left : $halfUp(bcmul($h['pool'], $l['qty'], 0), $total);
            $left = bcsub($left, $l['basis'], 0);
        }
        unset($l, $h);
    };
    $addLot = static function (string $k, array $lot) use (&$holdings, &$seq, $sortLots, $isAverage, $reallocate): void {
        $holdings[$k] ??= ['lots' => [], 'pool' => '0'];
        $lot['seq'] = $seq++;
        $holdings[$k]['lots'][] = $lot;
        $sortLots($holdings[$k]['lots']);
        if ($isAverage($k)) {
            $holdings[$k]['pool'] = bcadd($holdings[$k]['pool'], $lot['basis'], 0);
            $reallocate($k);
        }
    };
    $cashRow = static function (string $acct, string $date, int $amount, string $what, bool $leg, ?string $category, string $id) use (&$cash): void {
        $cash[$acct][] = ['date' => $date, 'amount' => $amount, 'what' => $what, 'trade_leg' => $leg, 'category' => $category, 'activity' => $id];
    };

    // Takes $qty (units) from a holding's lots, in FIFO order or by picks; returns the parts, each with its basis share (I4).
    $take = static function (string $k, string $qty, ?array $picks, string $date) use (&$holdings, $halfUp, $cmp, $isAverage, $units, $sec): array {
        $h = &$holdings[$k];
        $parts = [];
        if ($picks !== null) {
            $scale = $sec[explode('|', $k)[1]]['scale'];
            $sum = '0';
            foreach ($picks as $pick) {
                $sum = bcadd($sum, $units($pick['quantity'], $scale), 0);
            }
            if ($cmp($sum, $qty) !== 0) {
                throw new RuntimeException("Chosen lots sum to $sum, not $qty, on $date");
            }
            $order = [];
            foreach ($picks as $pick) {
                foreach ($h['lots'] as $j => $l) {
                    if ($l['origin'] === $pick['lot']) {
                        $order[] = [$j, $units($pick['quantity'], $scale)];
                    }
                }
            }
        } else {
            $order = [];
            $need = $qty;
            foreach ($h['lots'] as $j => $l) {
                if ($cmp($need, '0') <= 0) {
                    break;
                }
                $q = $cmp($l['qty'], $need) <= 0 ? $l['qty'] : $need;
                $order[] = [$j, $q];
                $need = bcsub($need, $q, 0);
            }
            if ($cmp($need, '0') > 0) {
                throw new RuntimeException("Selling more than held: $k on $date");
            }
        }
        foreach ($order as [$j, $q]) {
            $l = &$h['lots'][$j];
            if ($cmp($q, $l['qty']) > 0) {
                throw new RuntimeException("A pick is more than the lot holds: $k on $date");
            }
            if ($isAverage($k)) {
                $b = null; // shared afterwards from the sale's basis (I7)
            } elseif ($l['basis'] === null) {
                $b = null;
            } else {
                $b = $cmp($q, $l['qty']) === 0 ? $l['basis'] : $halfUp(bcmul($l['basis'], $q, 0), $l['qty']);
                $l['basis'] = bcsub($l['basis'], $b, 0);
            }
            $parts[] = ['origin' => $l['origin'], 'acquired' => $l['acquired'], 'qty' => $q, 'basis' => $b, 'basis_unknown' => $l['basis'] === null && ! $isAverage($k), 'lot_qty_before' => $l['qty']];
            $l['qty'] = bcsub($l['qty'], $q, 0);
            unset($l);
        }
        $h['lots'] = array_values(array_filter($h['lots'], static fn (array $l): bool => $l['qty'] !== '0'));
        unset($h);

        return $parts;
    };

    // A sale (or a trade's given side, or a network fee): pieces with proceeds shared (I5) and basis (I4, I7).
    $sell = static function (string $acct, string $sym, string $qty, int $net, ?array $picks, string $date, string $id, string $what) use (&$holdings, &$pieces, $take, $halfUp, $isAverage, $reallocate, $key, $term, $accounts, $fmt, $sec, $cmp): void {
        $k = $key($acct, $sym);
        $saleBasis = null;
        if ($isAverage($k)) {
            $poolQty = '0';
            foreach ($holdings[$k]['lots'] as $l) {
                $poolQty = bcadd($poolQty, $l['qty'], 0);
            }
            $saleBasis = $cmp($qty, $poolQty) === 0 ? $holdings[$k]['pool'] : $halfUp(bcmul($holdings[$k]['pool'], $qty, 0), $poolQty);
        }
        $parts = $take($k, $qty, $picks, $date);
        $leftProceeds = (string) $net;
        $leftBasis = $saleBasis;
        $n = count($parts);
        foreach ($parts as $j => $part) {
            $last = $j === $n - 1;
            $proceeds = $last ? $leftProceeds : $halfUp(bcmul((string) $net, $part['qty'], 0), $qty);
            $leftProceeds = bcsub($leftProceeds, $proceeds, 0);
            if ($saleBasis !== null) {
                $part['basis'] = $last ? $leftBasis : $halfUp(bcmul($saleBasis, $part['qty'], 0), $qty);
                $leftBasis = bcsub($leftBasis, $part['basis'], 0);
            }
            $basis = $part['basis'] === null ? null : (int) $part['basis'];
            $pieces[] = [
                'sale' => $id, 'what' => $what, 'account' => $acct, 'symbol' => $sym, 'origin' => $part['origin'],
                'quantity' => $fmt($part['qty'], $sec[$sym]['scale']), 'acquired' => $part['acquired'], 'sold' => $date,
                'proceeds' => (int) $proceeds, 'basis' => $basis, 'gain' => $basis === null ? null : (int) $proceeds - $basis,
                'term' => $term($part['acquired'], $date), 'basis_missing' => $basis === null,
                'tax_advantaged' => (bool) $accounts[$acct]['tax_advantaged'],
            ];
        }
        if ($saleBasis !== null) {
            $holdings[$k]['pool'] = bcsub($holdings[$k]['pool'], $saleBasis, 0);
            $reallocate($k);
        }
    };

    $snapshot = static function (array $keys) use (&$holdings, $fmt, $sec): array {
        $out = [];
        foreach ($keys as $k) {
            $sym = explode('|', $k)[1];
            $out[$k] = array_map(static fn (array $l): array => [
                'origin' => $l['origin'], 'acquired' => $l['acquired'], 'quantity_open' => $fmt($l['qty'], $sec[$sym]['scale']),
                'basis_open' => $l['basis'] === null ? null : (int) $l['basis'],
            ], $holdings[$k]['lots'] ?? []);
        }

        return $out;
    };

    $done = [];
    $apply = static function (array $a) use (&$holdings, &$received, &$steps, &$dropped, &$done, &$pieces, $byId, $units, $fmt, $sec, $key, $addLot, $cashRow, $sell, $take, $cmp, $snapshot, $reallocate, $check, $shownAs): void {
        if (isset($done[$a['id']])) {
            return;
        }
        $done[$a['id']] = true;
        $acct = $a['account'];
        $sym = $a['symbol'] ?? null;
        $scale = $sym !== null ? $sec[$sym]['scale'] : 0;
        $k = $sym !== null ? $key($acct, $sym) : null;
        $touched = $k !== null ? [$k] : [];
        switch ($a['kind']) {
            case 'opening':
                $addLot($k, ['origin' => $a['id'], 'acquired' => $a['acquired'], 'qty' => $units($a['quantity'], $scale), 'basis' => $a['basis'] === null ? null : (string) $a['basis']]);
                break;
            case 'buy':
                $addLot($k, ['origin' => $a['id'], 'acquired' => $a['date'], 'qty' => $units($a['quantity'], $scale), 'basis' => (string) ($a['amount'] + $a['fee'])]);
                $cashRow($acct, $a['date'], -($a['amount'] + $a['fee']), 'buy '.$sym, true, null, $a['id']);
                break;
            case 'reinvested_dividend':
                $addLot($k, ['origin' => $a['id'], 'acquired' => $a['date'], 'qty' => $units($a['quantity'], $scale), 'basis' => (string) $a['amount']]);
                $cashRow($acct, $a['date'], $a['amount'], 'dividend '.$sym.' (reinvested)', false, 'Income › Dividends', $a['id']);
                $cashRow($acct, $a['date'], -$a['amount'], 'reinvestment '.$sym, true, null, $a['id']);
                break;
            case 'received':
                $addLot($k, ['origin' => $a['id'], 'acquired' => $a['date'], 'qty' => $units($a['quantity'], $scale), 'basis' => (string) $a['value']]);
                $received[] = ['activity' => $a['id'], 'account' => $acct, 'symbol' => $sym, 'date' => $a['date'], 'quantity' => $a['quantity'], 'value' => $a['value'], 'memo' => $a['memo'] ?? null];
                break;
            case 'sell':
                $sell($acct, $sym, $units($a['quantity'], $scale), $a['amount'] - $a['fee'], $a['picks'] ?? null, $a['date'], $a['id'], 'sale');
                $cashRow($acct, $a['date'], $a['amount'] - $a['fee'], 'sell '.$sym, true, null, $a['id']);
                break;
            case 'trade':
                $sell($acct, $sym, $units($a['quantity'], $scale), $a['value'] - $a['fee'], null, $a['date'], $a['id'], 'trade');
                $got = $key($acct, $a['got_symbol']);
                $addLot($got, ['origin' => $a['id'], 'acquired' => $a['date'], 'qty' => $units($a['got_quantity'], $sec[$a['got_symbol']]['scale']), 'basis' => (string) $a['value']]);
                $touched[] = $got;
                break;
            case 'split':
                $beforeSplit = $snapshot([$k])[$k];
                foreach ($holdings[$k]['lots'] as &$l) {
                    $new = bcmul($l['qty'], (string) $a['ratio_new'], 0);
                    $q = bcdiv($new, (string) $a['ratio_old'], 0);
                    $rest = bcsub($new, bcmul($q, (string) $a['ratio_old'], 0), 0);
                    if ($rest !== '0') {
                        $dropped[] = ['activity' => $a['id'], 'origin' => $l['origin'], 'dropped' => $fmt($rest, $scale)];
                    }
                    $l['qty'] = $q;
                }
                unset($l);
                $reallocate($k);
                $afterSplit = $snapshot([$k])[$k];
                $same = count($beforeSplit) === count($afterSplit);
                foreach ($beforeSplit as $j => $l) {
                    $same = $same && $afterSplit[$j]['origin'] === $l['origin'] && $afterSplit[$j]['acquired'] === $l['acquired'] && $afterSplit[$j]['basis_open'] === $l['basis_open']
                        && bccomp(bcmul($l['quantity_open'], (string) $a['ratio_new'], 18), bcmul($afterSplit[$j]['quantity_open'], (string) $a['ratio_old'], 18), 18) === 0;
                }
                $check('split '.$a['id'].': every lot x '.$a['ratio_new'].' / '.$a['ratio_old'].', basis and dates unchanged', $same);
                break;
            case 'cash_in_lieu':
                $lotsBefore = $holdings[$k]['lots'];
                $sell($acct, $sym, $units($a['quantity'], $scale), $a['amount'], null, $a['date'], $a['id'], 'cash in lieu');
                $cashRow($acct, $a['date'], $a['amount'], 'cash in lieu '.$sym, true, null, $a['id']);
                $whole = '0';
                foreach ($holdings[$k]['lots'] as $l) {
                    $whole = bcadd($whole, $l['qty'], 0);
                }
                $check('cash in lieu '.$a['id'].': what is left is a whole number of shares', bcmod($whole, bcpow('10', (string) $scale), 0) === '0');
                $piece = end($pieces);
                $check('cash in lieu '.$a['id'].': the fraction comes from the earliest lot', $piece['origin'] === $lotsBefore[0]['origin'] && $piece['proceeds'] === $a['amount']);
                break;
            case 'symbol_change':
                $lotsBefore = $snapshot([$k]);
                $check('symbol change '.$a['id'].': '.$shownAs($sym, $a['date'])['symbol'].' from '.$a['date'].', lots untouched', $snapshot([$k]) === $lotsBefore && $shownAs($sym, $a['date'])['symbol'] === $a['new_symbol']);
                break;
            case 'interest':
                $cashRow($acct, $a['date'], $a['amount'], $a['memo'] ?? 'interest', false, $a['category'], $a['id']);
                break;
            case 'dividend':
                $cashRow($acct, $a['date'], $a['amount'], 'dividend '.$sym, false, 'Income › Dividends', $a['id']);
                $touched = [];
                break;
            case 'fee':
                $cashRow($acct, $a['date'], -$a['amount'], $a['memo'] ?? 'fee', false, $a['category'], $a['id']);
                break;
            case 'transfer_out':
            case 'transfer_in':
                $out = $a['kind'] === 'transfer_out' ? $a : $byId[$a['peer']];
                $in = $a['kind'] === 'transfer_in' ? $a : $byId[$a['peer']];
                $done[$out['id']] = $done[$in['id']] = true;
                $from = $key($out['account'], $sym);
                $to = $key($in['account'], $sym);
                $sent = $units($out['quantity'], $scale);
                $fee = $units($out['fee_quantity'], $scale);
                if ($cmp($fee, '0') > 0) {
                    if (($out['fee_value'] ?? null) === null) {
                        throw new RuntimeException('A network fee with no dollar value is refused: '.$out['id']);
                    }
                    $sell($out['account'], $sym, $fee, $out['fee_value'], null, $out['date'], $out['id'], 'network fee');
                }
                $moving = bcsub($sent, $fee, 0);
                $check('transfer '.$out['id'].': what arrives is what was sent less the fee', $cmp($moving, $units($in['quantity'], $scale)) === 0);
                foreach ($take($from, $moving, null, $out['date']) as $part) {
                    $addLot($to, ['origin' => $part['origin'], 'acquired' => $part['acquired'], 'qty' => $part['qty'], 'basis' => $part['basis']]);
                }
                $touched = [$from, $to];
                break;
            default:
                throw new RuntimeException('Unknown kind '.$a['kind']);
        }
        $steps[] = ['activity' => $a['id'], 'with' => $a['peer'] ?? null, 'date' => $a['date'], 'kind' => $a['kind'], 'account' => $acct, 'symbol' => $sym, 'shown_as' => $sym === null ? null : $shownAs($sym, $a['date'])['symbol'], 'lots_after' => $snapshot($touched)];
    };

    // ---------- run, taking a picture at each month end ----------
    $months = $p['months'];
    $ends = array_map($monthEnd, $months);
    $atEnd = [];
    $queue = $acts;
    foreach ($ends as $end) {
        while ($queue !== [] && $queue[0]['date'] <= $end) {
            $apply(array_shift($queue));
        }
        // A deep copy (strings, whole numbers and nulls only), so no reference is shared with later steps.
        $atEnd[$end] = json_decode(json_encode(['holdings' => $holdings, 'cash' => $cash], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
    foreach ($queue as $a) {
        $apply($a);
    }
    $check('every activity was applied', count($done) === count($acts));

    // ---------- values (I11) ----------
    $valueHolding = static function (string $k, array $h, string $date) use ($priceOn, $valueOf, $sec, $fmt, $shownAs): array {
        $sym = explode('|', $k)[1];
        $scale = $sec[$sym]['scale'];
        $price = $priceOn($sym, $date);
        $qty = '0';
        $value = 0;
        $basis = 0;
        $missing = false;
        foreach ($h['lots'] as $l) {
            $qty = bcadd($qty, $l['qty'], 0);
            if ($l['basis'] === null) {
                $missing = true;
            } else {
                $basis += (int) $l['basis'];
            }
            if ($price === null) {
                $value += $l['basis'] === null ? 0 : (int) $l['basis'];
            }
        }
        if ($price !== null) {
            $value = (int) $valueOf($qty, $scale, $price['units']); // the whole holding, rounded once
        }

        return [
            'shown_as' => $shownAs($sym, $date)['symbol'],
            'quantity' => $fmt($qty, $scale), 'price' => $price === null ? null : $fmt($price['units'], 12), 'price_date' => $price['date'] ?? null,
            'old_price' => $price !== null && $price['date'] !== $date, 'value' => $value, 'basis_open' => $missing ? null : $basis,
            'label' => $price === null ? ($missing ? 'basis missing and never priced' : 'at cost (no price)') : null,
        ];
    };
    $cashOn = static function (string $acct, array $cashRows, string $date) use ($accounts): int {
        $sum = $accounts[$acct]['opening_cash'];
        foreach ($cashRows[$acct] ?? [] as $r) {
            if ($r['date'] <= $date) {
                $sum += $r['amount'];
            }
        }

        return $sum;
    };

    // The household's other accounts: the earlier scripts' balances; October 31 is October 24 (nothing dated after it).
    $latest = '0000-00-00';
    foreach ([$year['rows'], $year['from_files']] as $list) {
        foreach ($list as $r) {
            $latest = max($latest, $r['date']);
        }
    }
    foreach ($year['transfers'] as $t) {
        $latest = max($latest, $t['date'], $t['other_date']);
    }
    foreach ($october['rows'] as $r) {
        $latest = max($latest, $r['date']);
    }
    foreach ($october['transfers'] as $t) {
        $latest = max($latest, $t['date'], $t['to_date']);
    }
    foreach ($plan04['new_accounts'] as $a) {
        $latest = max($latest, $a['opened']);
    }
    $check('nothing in the year, October or the 0.4 accounts is dated after October 24, 2026', $latest <= '2026-10-24');
    $otherBalances = [];
    foreach ($ends as $end) {
        $otherBalances[$end] = $end === '2026-10-31' ? $planExpected['balances_today'] : $yearExpected['balances'][$end];
    }
    foreach ($yearExpected['balances']['2026-10-24'] as $k => $b) {
        $check('October 24 balance of '.$k.' agrees between the 0.2 and 0.4 figures', $planExpected['balances_today'][$k] === $b);
    }

    $investAccounts = array_keys($accounts);
    $monthEnds = [];
    foreach ($ends as $end) {
        $snap = $atEnd[$end];
        $row = ['date' => $end, 'accounts' => [], 'net_worth_before' => 0, 'net_worth' => 0];
        foreach ($otherBalances[$end] as $k => $b) {
            $row['net_worth_before'] += $b;
            if (! isset($accounts[$k])) {
                $row['net_worth'] += $b;
            }
        }
        foreach ($investAccounts as $acct) {
            $cashNow = ($acct === 'hsa' ? $otherBalances[$end]['hsa'] : 0) + $cashOn($acct, $snap['cash'], $end);
            $hold = [];
            $holdValue = 0;
            foreach ($snap['holdings'] as $k => $h) {
                if (explode('|', $k)[0] !== $acct || $h['lots'] === []) {
                    continue;
                }
                $hold[explode('|', $k)[1]] = $v = $valueHolding($k, $h, $end);
                $holdValue += $v['value'];
            }
            $row['accounts'][$acct] = ['cash' => $cashNow, 'holdings' => $hold, 'holdings_value' => $holdValue, 'value' => $cashNow + $holdValue];
            $row['net_worth'] += $cashNow + $holdValue;
        }
        $monthEnds[] = $row;
    }

    // ---------- unrealized on October 31, 2026 (section H) ----------
    $finalEnd = end($ends);
    $unrealized = ['date' => $finalEnd, 'holdings' => [], 'accounts' => [], 'total' => ['value' => 0, 'basis_open' => 0, 'gain' => 0]];
    $pct = static function (int $gain, int $basis) use ($halfUp, $fmt): ?string {
        return $basis === 0 ? null : $fmt($halfUp((string) ($gain * 1000), (string) $basis), 1);
    };
    foreach ($atEnd[$finalEnd]['holdings'] as $k => $h) {
        if ($h['lots'] === []) {
            continue;
        }
        [$acct, $sym] = explode('|', $k);
        $v = $valueHolding($k, $h, $finalEnd);
        $gain = $v['basis_open'] === null ? null : $v['value'] - $v['basis_open'];
        // Never priced: gain $0.00 (value = basis), and no percent, shown "—" (Tony, December 13).
        $unrealized['holdings'][] = ['account' => $acct, 'symbol' => $sym] + $v + ['gain' => $gain, 'gain_percent' => $gain === null || $v['price'] === null ? null : $pct($gain, $v['basis_open'])];
        $unrealized['accounts'][$acct] ??= ['value' => 0, 'basis_open' => 0, 'gain' => 0];
        if ($gain !== null) {
            foreach (['value' => $v['value'], 'basis_open' => $v['basis_open'], 'gain' => $gain] as $f => $x) {
                $unrealized['accounts'][$acct][$f] += $x;
                $unrealized['total'][$f] += $x;
            }
        }
    }
    foreach ($unrealized['accounts'] as &$ua) {
        $ua['gain_percent'] = $pct($ua['gain'], $ua['basis_open']);
    }
    unset($ua);
    $unrealized['total']['gain_percent'] = $pct($unrealized['total']['gain'], $unrealized['total']['basis_open']);

    // ---------- the summaries (I13) ----------
    $summaries = [];
    foreach (['2025', '2026'] as $y) {
        $s = ['year' => $y, 'short' => ['proceeds' => 0, 'basis' => 0, 'gain' => 0, 'pieces' => 0], 'long' => ['proceeds' => 0, 'basis' => 0, 'gain' => 0, 'pieces' => 0], 'left_out_basis_missing' => 0, 'left_out_tax_advantaged' => 0, 'received_listed_apart' => []];
        foreach ($pieces as $pc) {
            if (substr($pc['sold'], 0, 4) !== $y) {
                continue;
            }
            if ($pc['tax_advantaged']) {
                $s['left_out_tax_advantaged']++;

                continue;
            }
            if ($pc['basis_missing']) {
                $s['left_out_basis_missing']++;

                continue;
            }
            $s[$pc['term']]['proceeds'] += $pc['proceeds'];
            $s[$pc['term']]['basis'] += $pc['basis'];
            $s[$pc['term']]['gain'] += $pc['gain'];
            $s[$pc['term']]['pieces']++;
        }
        foreach ($received as $r) {
            if (substr($r['date'], 0, 4) === $y) {
                $s['received_listed_apart'][] = $r;
            }
        }
        $summaries[$y] = $s;
    }

    // ---------- spending and money in and out (I12): trade legs left out ----------
    $legsByMonth = [];
    foreach ($cash as $acct => $rows) {
        foreach ($rows as $r) {
            $ym = substr($r['date'], 0, 7);
            $legsByMonth[$ym] ??= ['money_in_added' => [], 'money_out_added' => [], 'trade_legs_left_out' => 0, 'trade_legs' => []];
            if ($r['trade_leg']) {
                $legsByMonth[$ym]['trade_legs_left_out'] += $r['amount'];
                $legsByMonth[$ym]['trade_legs'][] = ['date' => $r['date'], 'account' => $acct, 'amount' => $r['amount'], 'what' => $r['what']];
            } elseif ($r['amount'] > 0) {
                $legsByMonth[$ym]['money_in_added'][$r['category']] = ($legsByMonth[$ym]['money_in_added'][$r['category']] ?? 0) + $r['amount'];
            } else {
                $legsByMonth[$ym]['money_out_added'][$r['category']] = ($legsByMonth[$ym]['money_out_added'][$r['category']] ?? 0) - $r['amount'];
            }
        }
    }
    ksort($legsByMonth);
    foreach ($acts as $a) {
        if ($a['kind'] === 'interest') {
            $ym = substr($a['date'], 0, 7);
            $interestThatMonth = array_sum(array_column(array_filter($acts, static fn (array $x): bool => $x['kind'] === 'interest' && substr($x['date'], 0, 7) === $ym), 'amount'));
            $check('interest '.$a['id'].': '.$ym.' money in gains exactly the interest, under '.$a['category'], ($legsByMonth[$ym]['money_in_added'][$a['category']] ?? null) === $interestThatMonth);
        }
    }
    // October 2026 again from the rows (transfers are apart in HouseholdRows): each category netted (a refund
    // lowers its money out), split lines as year.json gives them, rows with no category counted as they are;
    // then the investment rows of October.
    $octoberSplits = [];
    foreach ($year['october_splits'] as $s) {
        $octoberSplits[$s['date'].'|'.$s['account'].'|'.$s['bank'].'|'.$s['amount']] = $s['split'];
    }
    $byCategory = [];
    $octIn = 0;
    $octOut = 0;
    foreach ($october['rows'] as $r) {
        $lines = $octoberSplits[$r['date'].'|'.$r['account'].'|'.$r['bank'].'|'.$r['amount']] ?? [[$r['category'], $r['amount']]];
        foreach ($lines as [$category, $amount]) {
            if ($category === null) {
                $amount > 0 ? $octIn += $amount : $octOut -= $amount;

                continue;
            }
            $byCategory[$category] = ($byCategory[$category] ?? 0) + $amount;
        }
    }
    foreach ($byCategory as $category => $net) {
        str_starts_with($category, 'Income ›') ? $octIn += $net : $octOut -= $net;
    }
    $oct = $legsByMonth['2026-10'] ?? ['money_in_added' => [], 'money_out_added' => [], 'trade_legs_left_out' => 0, 'trade_legs' => []];
    $octWithInvest = ['total_in' => $octIn + array_sum($oct['money_in_added']), 'total_out' => $octOut + array_sum($oct['money_out_added'])];
    $yearOct = $yearExpected['actuals']['2026-10'];
    $check('October 2026 money out from the rows is the 0.2 figure', $octOut === $yearOct['total_out']);
    $check('October 2026 money in from the rows is the 0.2 figure', $octIn === $yearOct['total_in']);
    $check('October 2026 money out is unchanged by the trade legs', $octWithInvest['total_out'] === $yearOct['total_out']);
    $check('October 2026 money in is unchanged by the trade legs', $octWithInvest['total_in'] === $yearOct['total_in']);
    $check('October 2026 budget spending is unchanged', $yearExpected['home']['budget']['spent_all'] === $octWithInvest['total_out']);
    $octoberTotals = [
        'total_out' => $octWithInvest['total_out'], 'total_in' => $octWithInvest['total_in'],
        'budget_spent_all' => $yearExpected['home']['budget']['spent_all'], 'budget_spent_in_budgeted' => $yearExpected['home']['budget']['spent_in_budgeted'], 'budget_left' => $yearExpected['home']['budget']['left'],
        'trade_legs_left_out' => $oct['trade_legs'], 'if_legs_counted_total_out' => $octWithInvest['total_out'] - array_sum(array_filter(array_column($oct['trade_legs'], 'amount'), static fn (int $x): bool => $x < 0)),
    ];

    // ---------- conservation checks ----------
    foreach ($pieces as $pc) {
        $check('piece of '.$pc['sale'].' from '.$pc['origin'].' has a quantity above zero', bccomp($pc['quantity'], '0', 18) > 0);
    }
    foreach ($acts as $a) {
        if (in_array($a['kind'], ['sell', 'trade', 'cash_in_lieu'], true)) {
            $net = match ($a['kind']) {
                'sell' => $a['amount'] - $a['fee'], 'trade' => $a['value'] - $a['fee'], 'cash_in_lieu' => $a['amount'],
            };
            $sum = array_sum(array_column(array_filter($pieces, static fn (array $pc): bool => $pc['sale'] === $a['id'] && $pc['what'] !== 'network fee'), 'proceeds'));
            $check('the pieces of '.$a['id'].' share its net proceeds exactly', $sum === $net);
        }
    }
    // Basis in = basis out + basis open, per security (known basis only), across accounts.
    foreach ($sec as $sym => $s) {
        $in = 0;
        foreach ($acts as $a) {
            if (($a['symbol'] ?? null) === $sym) {
                $in += match ($a['kind']) {
                    'opening' => $a['basis'] ?? 0, 'buy' => $a['amount'] + $a['fee'], 'reinvested_dividend' => $a['amount'], 'received' => $a['value'], default => 0,
                };
            }
            if (($a['got_symbol'] ?? null) === $sym) {
                $in += $a['value'];
            }
        }
        $out = array_sum(array_map(static fn (array $pc): int => $pc['basis'] ?? 0, array_filter($pieces, static fn (array $pc): bool => $pc['symbol'] === $sym)));
        $open = 0;
        foreach ($holdings as $k => $h) {
            if (explode('|', $k)[1] === $sym) {
                foreach ($h['lots'] as $l) {
                    $open += $l['basis'] === null ? 0 : (int) $l['basis'];
                }
            }
        }
        $check($sym.': basis in = basis sold + basis open', $in === $out + $open);
    }

    // ---------- the importers' sample files ----------
    $imports = [];
    // Activity files: rows read through the mapping; each imported row is compared with the fixture's activity.
    $readActivity = static function (string $name, array $m) use ($readCsv, $here, $sec, $units, $fmt, $acts, $check): array {
        $rows = $readCsv($here.'/'.$m['file']);
        $c = $m['columns'];
        $cents = static function (?string $s) use ($units): ?int {
            return $s === null || $s === '' ? null : (int) $units($s, 2);
        };
        $result = ['rows' => count($rows), 'imported' => [], 'duplicates' => [], 'unknown_actions' => [], 'refused' => [], 'sign_flipped' => []];
        $seen = [];
        foreach ($rows as $r) {
            $action = $r[$c['action']];
            $kind = $m['actions'][$action] ?? null;
            if ($kind === null) {
                $result['unknown_actions'][] = ['line' => $r['line'], 'action' => $action];

                continue;
            }
            $sym = $r[$c['symbol']] !== '' ? $r[$c['symbol']] : null;
            $scale = $sym !== null ? $sec[$sym]['scale'] : 0;
            $qRaw = $r[$c['quantity']] ?? '';
            $q = $qRaw === '' ? null : $units($qRaw, $scale);
            $minusExpected = in_array($kind, ['sell', 'trade', 'transfer_out', 'cash_in_lieu'], true);
            if ($q !== null && $q !== '0' && (str_starts_with($q, '-') !== $minusExpected)) {
                $result['sign_flipped'][] = ['line' => $r['line'], 'kind' => $kind, 'quantity' => $qRaw, 'read_as' => $fmt(ltrim($q, '-'), $scale)];
            }
            $qty = $q === null ? null : $fmt(ltrim($q, '-'), $scale);
            if (isset($c['id'])) {
                $dupKey = $r[$c['id']];
            } else {
                $dupKey = implode('|', [$r[$c['date']], $kind, $sym, $qty, $r[$c['amount']]]);
            }
            if (isset($seen[$dupKey])) {
                $result['duplicates'][] = ['line' => $r['line'], 'same_as_line' => $seen[$dupKey], 'key' => $dupKey];

                continue;
            }
            $seen[$dupKey] = $r['line'];
            $act = ['line' => $r['line'], 'date' => $r[$c['date']], 'kind' => $kind, 'symbol' => $sym, 'quantity' => $qty];
            if ($name === 'brokerage') {
                $amount = $cents($r[$c['amount']]);
                $fee = $cents($r[$c['fee']]) ?? 0;
                $act += match ($kind) {
                    'buy' => ['amount' => -$amount - $fee, 'fee' => $fee],
                    'sell' => ['amount' => $amount + $fee, 'fee' => $fee],
                    'dividend', 'reinvested_dividend', 'fee', 'interest', 'cash_in_lieu' => ['amount' => abs($amount)],
                };
            } else {
                $value = $cents($r[$c['value']]);
                $feeValue = $cents($r[$c['fee_value']]);
                $feeQty = $r[$c['fee_quantity']] === '' ? null : $r[$c['fee_quantity']];
                if ($kind === 'trade' && $value === null) {
                    $result['refused'][] = ['line' => $r['line'], 'reason' => 'Coin for coin needs a dollar value.'];

                    continue;
                }
                if ($kind === 'transfer_out' && $feeQty !== null && $r[$c['fee_symbol']] === $sym && $feeValue === null) {
                    $result['refused'][] = ['line' => $r['line'], 'reason' => 'The network fee needs a dollar value.'];

                    continue;
                }
                $act += match ($kind) {
                    'buy', 'sell' => ['amount' => $value, 'fee' => $feeValue ?? 0],
                    'trade' => ['got_symbol' => $r[$c['other_symbol']], 'got_quantity' => $fmt($units($r[$c['other_quantity']], $sec[$r[$c['other_symbol']]]['scale']), $sec[$r[$c['other_symbol']]]['scale']), 'value' => $value, 'fee' => 0],
                    'received' => ['value' => $value],
                    'transfer_out' => ['fee_quantity' => $fmt($units($feeQty ?? '0', $scale), $scale), 'fee_value' => $feeValue ?? 0, 'other_account' => $m['transfer_account']],
                    'transfer_in' => ['other_account' => $m['transfer_account']],
                };
            }
            // The fixture's matching activity.
            $match = null;
            foreach ($acts as $a) {
                if ($a['account'] === $m['account'] && $a['date'] === $act['date'] && $a['kind'] === $kind && ($a['symbol'] ?? null) === $sym) {
                    $match = $a;
                }
            }
            $same = $match !== null;
            if ($same && $qty !== null) {
                $same = $fmt($units($match['quantity'], $scale), $scale) === $qty;
            }
            foreach (['amount', 'fee', 'value', 'fee_value', 'got_symbol'] as $f) {
                if ($same && array_key_exists($f, $act) && array_key_exists($f, $match)) {
                    $same = $match[$f] === $act[$f];
                }
            }
            if ($same && isset($act['fee_quantity'])) {
                $same = $fmt($units($match['fee_quantity'], $scale), $scale) === $act['fee_quantity'];
            }
            if ($same && isset($act['got_quantity'])) {
                $gs = $sec[$act['got_symbol']]['scale'];
                $same = $fmt($units($match['got_quantity'], $gs), $gs) === $act['got_quantity'];
            }
            $check($name.' line '.$r['line'].' imports as activity '.($match['id'] ?? '(none)'), $same);
            $act['activity'] = $match['id'] ?? null;
            if ($match !== null && isset($match['picks'])) {
                $act['note'] = 'imported as first in, first out; changed afterwards to the chosen lots';
            }
            $result['imported'][] = $act;
        }
        // Every fixture activity of the account that a file can carry is in it.
        $carried = array_filter($acts, static fn (array $a): bool => $a['account'] === $m['account'] && ! in_array($a['kind'], ['opening', 'split', 'symbol_change'], true));
        $check($name.': every activity of the account but opening positions, splits and symbol changes is in the file', count($carried) === count($result['imported']));

        return $result;
    };
    $imports['brokerage'] = $readActivity('brokerage', $p['imports']['brokerage']);
    $imports['exchange'] = $readActivity('exchange', $p['imports']['exchange']);

    // Prices.
    $perSymbol = [];
    foreach ($prices as $sym => $byDate) {
        $perSymbol[$sym] = count($byDate);
    }
    $missing = [];
    foreach ($sec as $sym => $s) {
        foreach ($ends as $end) {
            if (! isset($prices[$sym][$end])) {
                $missing[] = ['symbol' => $sym, 'date' => $end];
            }
        }
    }
    $imports['prices'] = ['rows' => count($priceRows), 'read' => array_sum($perSymbol), 'per_symbol' => $perSymbol, 'unknown_symbols_skipped' => $unknownPriceRows, 'month_ends_without_a_price' => $missing, 'never_priced' => array_values(array_diff(array_keys($sec), array_keys($prices)))];

    // Positions: sets prices (here the same as the price file's) and checks quantities; never changes a lot.
    $pm = $p['imports']['positions'];
    $posRows = $readCsv($here.'/'.$pm['file']);
    $keepQty = []; // by the symbol on the day, as the file gives it
    foreach ($atEnd[$pm['as_of']]['holdings'] as $k => $h) {
        [$acct, $sym] = explode('|', $k);
        if ($acct !== $pm['account'] || $h['lots'] === []) {
            continue;
        }
        $q = '0';
        foreach ($h['lots'] as $l) {
            $q = bcadd($q, $l['qty'], 0);
        }
        $keepQty[$shownAs($sym, $pm['as_of'])['symbol']] = $fmt($q, $sec[$sym]['scale']);
    }
    $differences = [];
    $pricesSet = [];
    $inFile = [];
    foreach ($posRows as $r) {
        $sym = $r['Symbol'];
        $key = $keyFor($sym, $pm['as_of']);
        $check('positions line '.$r['line'].': '.$sym.' is a security in Keep on '.$pm['as_of'], $key !== null);
        $scale = $sec[$key]['scale'];
        $fileQty = $fmt($units($r['Quantity'], $scale), $scale);
        $inFile[$sym] = true;
        if (($keepQty[$sym] ?? null) !== $fileQty) {
            $differences[] = ['symbol' => $sym, 'keep' => $keepQty[$sym] ?? null, 'file' => $fileQty, 'line' => $r['line']];
        }
        if ($r['Price'] !== '') {
            $pricesSet[] = ['symbol' => $sym, 'date' => $pm['as_of'], 'price' => $fmt($units($r['Price'], 12), 12)];
            $check('positions price of '.$sym.' is the price file\'s for '.$pm['as_of'], ($prices[$key][$pm['as_of']] ?? null) === $units($r['Price'], 12));
            $check('positions market value of '.$sym.' is quantity x price, half up', (int) $units($r['Market Value'], 2) === (int) $valueOf($units($r['Quantity'], $scale), $scale, $units($r['Price'], 12)));
        }
    }
    foreach ($keepQty as $sym => $q) {
        if (! isset($inFile[$sym])) {
            $differences[] = ['symbol' => $sym, 'keep' => $q, 'file' => null, 'line' => null];
        }
    }
    $imports['positions'] = ['as_of' => $pm['as_of'], 'rows' => count($posRows), 'keep_quantities' => $keepQty, 'differences' => $differences, 'prices_set' => $pricesSet];
    $check('the positions file has exactly one difference', count($differences) === 1);

    // ---------- headline figures ----------
    $feePiece = array_values(array_filter($pieces, static fn (array $pc): bool => $pc['what'] === 'network fee'));
    $lieuPiece = array_values(array_filter($pieces, static fn (array $pc): bool => $pc['what'] === 'cash in lieu'));
    $lastMonth = end($monthEnds);

    return [
        'about' => 'Worked out by tests/Support/HouseholdInvest/expectations.php from invest.json and samples/, with the other accounts\' balances from ../HouseholdYear/expected.json and ../HouseholdPlan/expected.json, without Keep\'s code. Cents; money out is minus in cash; quantities and prices are text at their scale.',
        'counts' => [
            'securities' => count($sec), 'activities' => count($acts), 'lots_made' => $seq, 'lots_open_at_end' => array_sum(array_map(static fn (array $h): int => count($h['lots']), $holdings)),
            'sale_pieces' => count($pieces), 'price_rows' => count($priceRows), 'prices_read' => array_sum($perSymbol),
        ],
        'headline' => [
            'summary_2025' => ['short' => $summaries['2025']['short'], 'long' => $summaries['2025']['long']],
            'summary_2026' => ['short' => $summaries['2026']['short'], 'long' => $summaries['2026']['long']],
            'network_fee_piece' => $feePiece[0] ?? null,
            'cash_in_lieu_piece' => $lieuPiece[0] ?? null,
            'unrealized_2026_10_31' => $unrealized['total'],
            'net_worth_2026_10_31' => $lastMonth['net_worth'],
            'net_worth_before_investments_2026_10_31' => $lastMonth['net_worth_before'],
        ],
        'term_cases' => $termCases,
        'symbols' => $symbolHistory,
        'steps' => $steps,
        'split_dropped' => $dropped,
        'lots_at_end' => $snapshot(array_keys($holdings)),
        'sale_pieces' => $pieces,
        'summaries' => $summaries,
        'received' => $received,
        'unrealized' => $unrealized,
        'month_ends' => $monthEnds,
        'cash' => $cash,
        'income_and_spending_by_month' => $legsByMonth,
        'october_2026' => $octoberTotals,
        'imports' => $imports,
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($invest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($invest['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($invest['checks']['failed'])." cross-checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo "PASS: expected.json is current.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target."\n";
}

return $invest;
