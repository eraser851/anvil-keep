<?php

namespace Tests\Support;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Budget\BudgetService;
use App\Categories\CategoryService;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Import;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\Transaction;
use App\Money\Money;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Rules\RuleService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use RuntimeException;

/**
 * The Moreno household's twelve months (KEEP_0.2_PLAN.md, step 2), built
 * through Keep's own services the way BuildsTheHousehold builds October: the
 * accounts opened on October 31, 2025, a year of statement files imported as
 * they came (Northfield's CSV for checking, Lakeshore's QFX for the Visa and
 * the Emergency Fund, Pinecrest's CSV for the Mastercard), each file's rows
 * given their categories, names and memos, the transfers marked or linked,
 * the cash and the HSA typed by hand; then October exactly as the 0.1
 * fixture has it (BuildsTheHousehold::importTheAutumn), with its five files.
 *
 * The rows are in HouseholdYear/year.json; what the year must add up to is in
 * HouseholdYear/expected.json, worked out without Keep's code by
 * HouseholdYear/expectations.php. Every 0.1 figure for October, and every
 * balance on September 30 and October 24, is the same as the 0.1 fixture's.
 *
 * addTheYearsPlans() then adds the 0.2 parts of year.json through Keep 0.2's
 * services: the splits, the budgets with their rollover categories and
 * expected pay, envelope mode's assignments and moves, the rules, and the
 * recurring items (confirmed from detection's proposals, or added by hand).
 */
trait BuildsTheYear
{
    use BuildsTheHousehold;

    /** @var array<string, mixed> year.json */
    protected array $year = [];

    /** @var array<string, Import> the year's own statement files, by name */
    protected array $yearImports = [];

    /** @var array<string, array<string, array<string, mixed>>> by file name: line or FITID => the row or transfer side it holds */
    private array $fileEntries = [];

    /** @var array<int, true> the transfers (by their place in year.json) already marked or linked */
    private array $joined = [];

    /** @return array<string, mixed> */
    protected function yearData(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdYear/year.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function yearExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function buildTheYear(): void
    {
        $this->year = $year = $this->yearData();
        $household = $this->household();
        $categories = app(CategoryService::class);
        $accounts = app(AccountService::class);

        // The starter categories, and Video rentals, used until it was retired on August 2.
        $this->at('2025-10-31 09:00');
        $categories->installStarterSet();

        // The eight accounts, opened at their balances at the end of October 31, 2025.
        $this->at('2025-10-31 10:00');
        foreach ($household['accounts'] as $row) {
            $this->accounts[$row['key']] = $accounts->add(
                $row['name'],
                AccountKind::from($row['kind']),
                Money::ofMinor($year['opening'][$row['key']]),
                '2025-10-31',
                $row['institution'],
                $row['last_four'],
            );
        }

        $this->at('2025-11-01 09:00');
        $video = $categories->add(CategoryGroup::query()->where('name', 'Fun')->firstOrFail(), 'Video rentals');

        // Everything before September 26, 2026, in the order it happened.
        $events = [];
        foreach ($year['files'] as $file) {
            $events[] = [$file['imported_at'], 'file', $file];
        }
        foreach ($year['rows'] as $row) {
            if ($row['source'] === 'typed') {
                $events[] = [$row['date'].' 21:00', 'typed', $row];
            }
        }
        foreach ($household['archived'] as $old) {
            $events[] = ['2026-01-01 09:00', 'open-archived', $old];
            $events[] = [$old['archived'].' 09:00', 'archive', $old];
        }
        $events[] = ['2026-08-02 09:00', 'retire', $video];
        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $later = [];
        foreach ($events as [$moment, $kind, $what]) {
            if ($moment >= '2026-09-26 18:48') {
                $later[] = [$moment, $kind, $what];

                continue;
            }
            $this->at($moment);
            $this->yearEvent($kind, $what);
        }

        // September 26 to October 24: the 0.1 fixture's own steps and files.
        $this->importTheAutumn($household);

        // Then what the 0.1 steps leave for the year: the September rows of the 0.1 files
        // given their categories, the Mastercard's September statement (downloaded late),
        // the cash typed for the last days of September, and the September card payments linked.
        $this->at('2026-10-24 12:05');
        $this->settleYearRows($year['from_files'], fn (array $row): Transaction => $this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']));
        foreach ($later as [$moment, $kind, $what]) {
            $this->at($moment < '2026-10-24 12:10' ? '2026-10-24 12:10' : $moment);
            $this->yearEvent($kind, $what);
        }
        $this->at('2026-10-24 12:20');
        $this->joinReadyTransfers();

        if (count($this->joined) !== count($year['transfers'])) {
            throw new RuntimeException('Not every transfer of the year was marked or linked.');
        }
        $this->at('2026-10-24 12:30');
    }

    /**
     * Keep 0.2's parts of the year, on October 24 after the 0.1 steps: the
     * splits, the budgets, envelope mode's assignments and moves, the rules
     * and the recurring items. Nothing here changes a transaction's amount,
     * date or account, so every balance stays the same.
     */
    protected function addTheYearsPlans(): void
    {
        $year = $this->year;
        $splits = app(SplitService::class);
        $budget = app(BudgetService::class);

        // The splits: the year's, then Costco's kettle in October.
        $this->at('2026-10-24 12:40');
        foreach ($year['rows'] as $row) {
            if (isset($row['split'])) {
                $splits->split($this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']), $this->lines($row['split']));
            }
        }
        foreach ($year['october_splits'] as $s) {
            $splits->split($this->transaction($s['account'], $s['date'], $s['bank'], $s['amount']), $this->lines($s['split']));
        }

        // The budgets, month by month as they were set, the rollover categories and the pay expected.
        $this->at('2026-10-24 12:45');
        foreach ($year['budget']['set'] as $month => $amounts) {
            $budget->setAmounts($month, $this->byCategory($amounts));
        }
        foreach ($year['budget']['expected_in'] as $month => $amounts) {
            $budget->setAmounts($month, $this->byCategory($amounts));
        }
        foreach ($year['budget']['rollover'] as $label) {
            $budget->setRollover($this->category($label), true);
        }

        // Envelope mode's extra assignments (from To assign, on each month's first day) and its moves.
        foreach ($year['envelope']['extra'] as $month => $amounts) {
            foreach ($amounts as $label => $cents) {
                $budget->move($month.'-01', null, $this->category($label), Money::ofMinor($cents));
            }
        }
        foreach ($year['envelope']['moves'] as $move) {
            $budget->move($move['date'], $this->category($move['from']), $this->category($move['to']), Money::ofMinor($move['amount']), $move['memo'] ?? null);
        }

        // The rules, in order.
        $this->at('2026-10-24 12:50');
        $ops = ['starts with' => Rule::STARTS_WITH, 'contains' => Rule::CONTAINS, 'is' => Rule::IS];
        foreach ($year['rules'] as $r) {
            app(RuleService::class)->add([
                'name' => $r['name'],
                'match_field' => $r['when']['field'] === 'bank' ? Rule::BANK : Rule::PAYEE,
                'match_op' => $ops[$r['when']['op']],
                'match_text' => $r['when']['text'],
                'account_id' => isset($r['when']['account']) ? $this->accounts[$r['when']['account']]->id : null,
                'direction' => $r['when']['direction'] ?? null,
                'amount_max' => isset($r['when']['amount_max']) ? Money::ofMinor($r['when']['amount_max']) : null,
                'set_payee' => $r['set']['payee'] ?? null,
                'set_category_id' => isset($r['set']['category']) ? $this->category($r['set']['category'])->id : null,
                'set_transfer_account_id' => isset($r['set']['transfer']) ? $this->accounts[$r['set']['transfer']]->id : null,
                'enabled' => $r['on'],
            ]);
        }

        // The recurring items: confirmed from detection's proposals, or added by hand.
        $this->at('2026-10-24 12:55');
        $recurring = app(RecurringService::class);
        foreach ($year['recurring'] as $r) {
            $direction = $r['amount'] < 0 ? 'out' : 'in';
            $proposal = $r['added'] === 'confirmed' ? $recurring->proposal($r['payee'], $direction, '2026-10-24') : null;

            $item = $proposal !== null
                ? $recurring->confirm($proposal, ['name' => $r['name'], 'kind' => $r['kind'], 'category_id' => $this->category($r['category'])?->id])
                : $recurring->add([
                    'name' => $r['name'],
                    'kind' => $r['kind'],
                    'payee' => $r['payee'],
                    'account_id' => $this->accounts[$r['account']]->id,
                    'category_id' => $this->category($r['category'])?->id,
                    'transfer_account_id' => isset($r['transfer_to']) ? $this->accounts[$r['transfer_to']]->id : null,
                    'rhythm' => Rhythm::from($r['rhythm']),
                    'amount' => Money::ofMinor($r['amount']),
                    'about' => $r['about'],
                    'next_date' => $r['next'] ?? $r['cancelled'],
                ]);

            if ($r['status'] === RecurringItem::CANCELLED) {
                $recurring->cancel($item, $r['cancelled']);
            }

            if ($r['review'] ?? false) {
                $recurring->setReview($item, true);
            }
        }

        $this->at('2026-10-24 13:00');
    }

    /**
     * year.json's split lines as Keep's: [category, amount, memo].
     *
     * @param  list<array{0: string|null, 1: int, 2?: string}>  $lines
     * @return list<SplitLine>
     */
    private function lines(array $lines): array
    {
        return array_map(fn (array $l): SplitLine => new SplitLine($this->category($l[0])?->id, Money::ofMinor($l[1]), $l[2] ?? null), $lines);
    }

    /**
     * @param  array<string, int>  $amounts  "Food › Groceries" => cents
     * @return array<int, Money>
     */
    private function byCategory(array $amounts): array
    {
        $byId = [];
        foreach ($amounts as $label => $cents) {
            $byId[$this->category($label)->id] = Money::ofMinor($cents);
        }

        return $byId;
    }

    /** @param  array<string, mixed>|Category  $what */
    private function yearEvent(string $kind, array|Category $what): void
    {
        match ($kind) {
            'file' => $this->importYearFile($what),
            'typed' => app(TransactionService::class)->add(
                $this->accounts[$what['account']],
                $what['date'],
                Money::ofMinor($what['amount']),
                $what['payee'],
                $this->category($what['category'])?->id,
                $what['memo'],
            ),
            'open-archived' => $this->accounts[$what['key']] = app(AccountService::class)->add($what['name'], AccountKind::from($what['kind']), Money::zero(), '2026-01-01', $what['institution'], $what['last_four']),
            'archive' => app(AccountService::class)->archive($this->accounts[$what['key']]),
            'retire' => app(CategoryService::class)->retire($what),
            default => throw new RuntimeException("Unknown event {$kind}"),
        };
    }

    /**
     * Import one of the year's statement files, then give its rows their
     * categories (one batch per category), names and memos, and mark or link
     * the transfers whose two sides are now in Keep.
     *
     * @param  array<string, mixed>  $file
     */
    private function importYearFile(array $file): void
    {
        $bytes = match ($file['format']) {
            'northfield-csv' => $this->northfieldCsv($file),
            'lakeshore-qfx' => $this->lakeshoreQfx($file),
            'pinecrest-csv' => $this->pinecrestCsv($file),
        };
        $accounts = [];
        if ($file['format'] === 'lakeshore-qfx') {
            foreach ($file['accounts'] as $i => $key) {
                $accounts[$i + 1] = $this->accounts[$key]->id;
            }
        }
        $request = new ImportRequest($file['id'], $bytes, $file['format'] === 'lakeshore-qfx' ? null : $this->accounts[$file['accounts'][0]]->id);
        $import = $this->yearImports[$file['id']] = app(ImportService::class)->commit($request->with(['accounts' => $accounts]));

        if ($import->added_count !== count($this->fileEntries[$file['id']])) {
            throw new RuntimeException("{$file['id']}: {$import->added_count} rows added, not ".count($this->fileEntries[$file['id']]));
        }

        $this->at($this->moment(10));
        $rows = array_values(array_filter($this->year['rows'], static fn (array $r): bool => $r['source'] === $file['id']));
        $this->settleYearRows($rows, fn (array $row): Transaction => $this->fromFile($file['id'], $row));

        $this->at($this->moment(10));
        $this->joinReadyTransfers();
    }

    /** Mark or link every transfer whose sides are both in Keep now. */
    private function joinReadyTransfers(): void
    {
        foreach ($this->year['transfers'] as $i => $t) {
            $ready = $this->isImported($t['source']) && ($t['other_source'] === 'marked' || $this->isImported($t['other_source']));
            if ($ready && ! isset($this->joined[$i])) {
                $this->joinTransfer($t);
                $this->joined[$i] = true;
            }
        }
    }

    private function isImported(string $source): bool
    {
        return isset($this->yearImports[$source]) || isset($this->imports[$source]);
    }

    /** @param  array<string, mixed>  $t */
    private function joinTransfer(array $t): void
    {
        $transfers = app(TransferService::class);
        $side = $this->fromFile($t['source'], ['date' => $t['date'], 'account' => $t['account'], 'bank' => $t['bank'], 'amount' => $t['amount']]);

        if ($t['other_source'] === 'marked') {
            $transfers->markWithNewSide($side, $this->accounts[$t['other']], $t['other_payee']);

            return;
        }

        $other = $this->fromFile($t['other_source'], ['date' => $t['other_date'], 'account' => $t['other'], 'bank' => $t['other_bank'], 'amount' => -$t['amount']]);
        $transfers->link($side, $other);
    }

    /**
     * The transaction a file's row became: found by the file's line (CSV) or
     * the bank's id (QFX) for the year's files, or by date, text and amount
     * for the 0.1 files.
     *
     * @param  array<string, mixed>  $row
     */
    private function fromFile(string $source, array $row): Transaction
    {
        if (! isset($this->yearImports[$source])) {
            return $this->transaction($row['account'], $row['date'], $row['bank'], $row['amount']);
        }

        foreach ($this->fileEntries[$source] as $ref => $entry) {
            if ($entry['date'] === $row['date'] && $entry['account'] === $row['account'] && $entry['bank'] === $row['bank'] && $entry['amount'] === $row['amount'] && ! isset($entry['used'])) {
                $query = Transaction::query()->where('import_id', $this->yearImports[$source]->id)->where('account_id', $this->accounts[$row['account']]->id);
                $found = str_starts_with((string) $ref, 'line:')
                    ? $query->where('import_line', (int) substr((string) $ref, 5))->firstOrFail()
                    : $query->where('fitid', substr((string) $ref, 6))->firstOrFail();
                $this->fileEntries[$source][$ref]['used'] = true;

                return $found;
            }
        }

        throw new RuntimeException("{$source}: no row {$row['date']} {$row['bank']} {$row['amount']}");
    }

    /**
     * Categories one batch per category, then names and memos.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): Transaction  $find
     */
    private function settleYearRows(array $rows, callable $find): void
    {
        $found = [];
        foreach ($rows as $i => $row) {
            $found[$i] = $find($row);
        }

        $byCategory = [];
        foreach ($rows as $i => $row) {
            if ($row['category'] !== null) {
                $byCategory[$row['category']][] = $found[$i]->id;
            }
        }
        foreach ($byCategory as $label => $ids) {
            app(TransactionService::class)->categorize($ids, $this->category($label)->id);
        }

        foreach ($rows as $i => $row) {
            $changes = [];
            if ($row['payee'] !== $row['bank']) {
                $changes['payee'] = $row['payee'];
            }
            if ($row['memo'] !== null && $row['memo'] !== $found[$i]->memo) {
                $changes['memo'] = $row['memo'];
            }
            if ($changes !== []) {
                app(TransactionService::class)->edit($found[$i]->refresh(), $changes);
            }
        }
    }

    /** The clock moved on by some minutes, as "Y-m-d H:i". */
    private function moment(int $minutes): string
    {
        return now()->addMinutes($minutes)->format('Y-m-d H:i');
    }

    // ---------- the statement files, written the way each bank writes them ----------

    /**
     * Every row and transfer side a file holds, in date order.
     *
     * @param  array<string, mixed>  $file
     * @return list<array<string, mixed>>
     */
    private function entriesOf(array $file, string $account): array
    {
        $entries = [];
        foreach ($this->year['rows'] as $row) {
            if ($row['source'] === $file['id'] && $row['account'] === $account) {
                $entries[] = ['date' => $row['date'], 'account' => $account, 'bank' => $row['bank'], 'amount' => $row['amount'], 'file_memo' => $row['file_memo'] ?? null];
            }
        }
        foreach ($this->year['transfers'] as $t) {
            if ($t['source'] === $file['id'] && $t['account'] === $account) {
                $entries[] = ['date' => $t['date'], 'account' => $account, 'bank' => $t['bank'], 'amount' => $t['amount'], 'file_memo' => null];
            }
            if ($t['other_source'] === $file['id'] && $t['other'] === $account) {
                $entries[] = ['date' => $t['other_date'], 'account' => $account, 'bank' => $t['other_bank'], 'amount' => -$t['amount'], 'file_memo' => null];
            }
        }
        usort($entries, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $entries;
    }

    /** An account's balance at the end of a day, from year.json alone (what the bank's file says). */
    private function bankBalance(string $account, string $day): int
    {
        $balance = $this->year['opening'][$account];
        foreach ($this->year['rows'] as $row) {
            if ($row['account'] === $account && $row['date'] <= $day) {
                $balance += $row['amount'];
            }
        }
        foreach ($this->year['from_files'] as $row) {
            if ($row['account'] === $account && $row['date'] <= $day) {
                $balance += $row['amount'];
            }
        }
        foreach ($this->year['transfers'] as $t) {
            if ($t['account'] === $account && $t['date'] <= $day) {
                $balance += $t['amount'];
            }
            if ($t['other'] === $account && $t['other_date'] <= $day) {
                $balance -= $t['amount'];
            }
        }

        return $balance;
    }

    private static function plain(int $cents): string
    {
        return Money::ofMinor(abs($cents))->toPlainString();
    }

    /** @param  array<string, mixed>  $file */
    private function northfieldCsv(array $file): string
    {
        $balance = $this->bankBalance('chk', date('Y-m-d', strtotime($file['from'].' -1 day')));
        $lines = ['"Transaction Date","Posted Date","Description","Debit","Credit","Balance","Memo"'];
        $this->fileEntries[$file['id']] = [];
        foreach ($this->entriesOf($file, 'chk') as $entry) {
            $balance += $entry['amount'];
            $day = date('m/d/Y', strtotime($entry['date']));
            $cells = [$day, $day, $entry['bank'], $entry['amount'] < 0 ? self::plain($entry['amount']) : '', $entry['amount'] > 0 ? self::plain($entry['amount']) : '', Money::ofMinor($balance)->toPlainString(), $entry['file_memo'] ?? ''];
            $lines[] = implode(',', array_map(static fn (string $c): string => '"'.str_replace('"', '""', $c).'"', $cells));
            $this->fileEntries[$file['id']]['line:'.count($lines)] = $entry;
        }

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }

    /** @param  array<string, mixed>  $file */
    private function pinecrestCsv(array $file): string
    {
        $entries = $this->entriesOf($file, 'mc');
        $kinds = ['SPROUTS' => 'Groceries', 'WALGREENS' => 'Health Care', 'PANERA' => 'Dining', 'SQ *' => 'Dining', 'LYFT' => 'Travel', 'DISNEY' => 'Entertainment', 'PLAYSTATION' => 'Entertainment', 'AUTOPAY' => 'Payment', 'ONLINE PAYMENT' => 'Payment'];
        $lines = ['Trans. Date,Post Date,Description,Amount,Category'];
        $this->fileEntries[$file['id']] = [];
        // Newest first, as Pinecrest lists them.
        foreach (array_reverse($entries) as $entry) {
            $kind = 'Other';
            foreach ($kinds as $start => $name) {
                if (str_starts_with($entry['bank'], $start)) {
                    $kind = $name;
                    break;
                }
            }
            $posted = date('n/j/Y', strtotime($entry['date'].' +1 day'));
            $amount = ($entry['amount'] < 0 ? '' : '-').self::plain($entry['amount']);
            $lines[] = implode(',', [date('n/j/Y', strtotime($entry['date'])), $posted, $entry['bank'], $amount, $kind]);
            $this->fileEntries[$file['id']]['line:'.count($lines)] = $entry;
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /** @param  array<string, mixed>  $file */
    private function lakeshoreQfx(array $file): string
    {
        $this->fileEntries[$file['id']] = [];
        $index = array_search($file['id'], array_column($this->year['files'], 'id'), true);
        $statements = [];
        foreach ($file['accounts'] as $key) {
            $list = [];
            foreach ($this->entriesOf($file, $key) as $n => $entry) {
                $fitid = str_replace('-', '', $entry['date']).'0355'.($key === 'visa' ? '8' : '9').sprintf('%02d%03d', $index, $n + 1);
                $this->fileEntries[$file['id']]['fitid:'.$fitid] = $entry;
                $list[] = "<STMTTRN>\n<TRNTYPE>".($entry['amount'] < 0 ? 'DEBIT' : 'CREDIT')."\n<DTPOSTED>".str_replace('-', '', $entry['date'])."120000[0:GMT]\n<TRNAMT>".($entry['amount'] < 0 ? '-' : '').self::plain($entry['amount'])."\n<FITID>{$fitid}\n<NAME>".str_replace('&', '&amp;', (string) $entry['bank'])."\n</STMTTRN>";
            }
            $ledger = $this->bankBalance($key, $file['to']);
            $range = '<DTSTART>'.str_replace('-', '', $file['from'])."\n<DTEND>".str_replace('-', '', $file['to']);
            $balance = '<BALAMT>'.($ledger < 0 ? '-' : '').self::plain($ledger)."\n<DTASOF>".str_replace('-', '', $file['to']);
            $statements[] = $key === 'visa'
                ? "<CREDITCARDMSGSRSV1>\n<CCSTMTTRNRS>\n<TRNUID>1\n<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<CCSTMTRS>\n<CURDEF>USD\n<CCACCTFROM>\n<ACCTID>9999000011117741\n</CCACCTFROM>\n<BANKTRANLIST>\n{$range}\n".implode("\n", $list)."\n</BANKTRANLIST>\n<LEDGERBAL>\n{$balance}\n</LEDGERBAL>\n</CCSTMTRS>\n</CCSTMTTRNRS>\n</CREDITCARDMSGSRSV1>"
                : "<BANKMSGSRSV1>\n<STMTTRNRS>\n<TRNUID>2\n<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<STMTRS>\n<CURDEF>USD\n<BANKACCTFROM>\n<BANKID>999000123\n<ACCTID>000123451186\n<ACCTTYPE>SAVINGS\n</BANKACCTFROM>\n<BANKTRANLIST>\n{$range}\n".implode("\n", $list)."\n</BANKTRANLIST>\n<LEDGERBAL>\n{$balance}\n</LEDGERBAL>\n</STMTRS>\n</STMTTRNRS>\n</BANKMSGSRSV1>";
        }
        $server = str_replace('-', '', substr($file['imported_at'], 0, 10)).'180000.000[-7:PDT]';

        return "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nSECURITY:NONE\nENCODING:USASCII\nCHARSET:1252\nCOMPRESSION:NONE\nOLDFILEUID:NONE\nNEWFILEUID:NONE\n\n<OFX>\n<SIGNONMSGSRSV1>\n<SONRS>\n<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<DTSERVER>{$server}\n<LANGUAGE>ENG\n<FI>\n<ORG>Lakeshore Bank\n<FID>5571\n</FI>\n<INTU.BID>5571\n<INTU.USERID>dmoreno77\n</SONRS>\n</SIGNONMSGSRSV1>\n".implode("\n", $statements)."\n</OFX>\n";
    }
}
