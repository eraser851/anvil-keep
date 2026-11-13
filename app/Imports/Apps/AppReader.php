<?php

namespace App\Imports\Apps;

use App\Export\TransactionCsv;
use App\Imports\AppRow;
use App\Imports\Csv\CsvFile;
use App\Imports\Csv\CsvReader;
use App\Imports\ImportFileException;
use App\Imports\StatementRow;
use App\Imports\TextEncoding;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;

/**
 * Reads a file from another app (Keep 0.3, plan decision W10; mockup
 * questions WM18 to WM20) into statement rows, each with what the app says
 * beyond a bank: the payee, the category by the app's name, split lines and
 * transfers.
 *
 * - YNAB's register export (a CSV): Account, Date (month first), Payee,
 *   Category Group/Category, Memo, Outflow and Inflow. A payee
 *   "Transfer : Savings" is a transfer to that account.
 * - Mint's and Monarch's transactions exports (one choice; told apart by
 *   their column names, WM18). Mint: Date (month first), Description,
 *   Original Description, Amount always plus with Transaction Type debit or
 *   credit, Category, Account Name, Notes. Monarch: Date (year first),
 *   Merchant, Category, Account, Original Statement, Notes, a signed Amount.
 *   The category Transfer is a transfer.
 * - QIF (Quicken and many banks): D date (month first, or day first when
 *   you say so, and Quicken's 9/15'25), T amount, P payee, M memo, L
 *   category or [account] for a transfer, S/E/$ split lines, ^ the end.
 * - Keep's own export (recognized by its columns): one row per transaction
 *   or per split line with the transaction's id, put back together.
 *
 * These are read to each format's published description; they were tested
 * with sample files written to it, not with files from those apps. Line
 * ends may be Windows', Unix's or old Mac's.
 */
final class AppReader
{
    /** The source a file is, by its name and what it holds: QIF and Keep's export are recognized; null otherwise. */
    public static function detect(string $bytes, string $fileName): ?string
    {
        [$text] = TextEncoding::decode($bytes);
        $start = ltrim(substr($text, 0, 400));

        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'qif' || preg_match('/^!(Type|Account|Option)/i', $start) === 1) {
            return AppSource::QIF;
        }

        $first = strtok(str_replace("\r", "\n", $start), "\n");

        if (is_string($first) && self::cells($first) === TransactionCsv::HEADER) {
            return AppSource::KEEP;
        }

        return null;
    }

    /**
     * @throws ImportFileException when the file isn't what the source says
     */
    public function read(string $bytes, string $source, bool $dayFirst = false): AppFile
    {
        return match ($source) {
            AppSource::YNAB => $this->ynab((new CsvReader)->read($bytes)),
            AppSource::MINT_MONARCH => $this->mintOrMonarch((new CsvReader)->read($bytes)),
            AppSource::KEEP => $this->keep((new CsvReader)->read($bytes)),
            AppSource::QIF => $this->qif($bytes, $dayFirst),
            default => throw new ImportFileException('Choose where the file comes from.'),
        };
    }

    // ---------------------------------------------------------------------
    // YNAB

    private function ynab(CsvFile $file): AppFile
    {
        $cell = $this->columns($file, ['Account', 'Date', 'Payee', 'Memo', 'Outflow', 'Inflow'], 'a YNAB register export');
        $names = $file->columnNames();
        $hasJoined = in_array('Category Group/Category', $names, true);
        $rows = [];
        $accounts = [];

        foreach ($file->dataRows() as $line => $cells) {
            $get = fn (string $column): string => $cell($cells, $column);
            $payee = $get('Payee');
            $transfer = str_starts_with($payee, 'Transfer : ') ? trim(substr($payee, 11)) : null;
            $category = $hasJoined ? $get('Category Group/Category') : trim($cell($cells, 'Category Group').': '.$cell($cells, 'Category'), ': ');
            $account = $get('Account');
            $accounts[$account] = true;
            [$date, $problem] = self::monthFirst($get('Date'), false);
            $amount = null;

            if ($problem === null) {
                [$amount, $problem] = self::inMinusOut($get('Inflow'), $get('Outflow'));
            }

            $rows[] = new StatementRow($line, $date, $amount, $payee === '' ? '(no description)' : $payee, self::blank($get('Memo')), null, self::raw($names, $cells), $problem, null,
                new AppRow($payee === '' ? null : $payee, $transfer !== null || $category === '' ? null : $category, null, $transfer, $account === '' ? null : $account));
        }

        return new AppFile(AppSource::YNAB, 'YNAB register export', 'YNAB', $rows, array_keys(array_filter($accounts, static fn ($v, $k): bool => $k !== '', ARRAY_FILTER_USE_BOTH)), [
            'Date' => 'Date, month/day/year',
            'Payee' => 'Payee',
            'Amount' => 'Inflow less Outflow',
            'Category' => $hasJoined ? 'Category Group/Category' : 'Category Group: Category',
            'Memo' => 'Memo',
        ], $this->readNotes($rows, 'YNAB puts all money in under one category, Ready to Assign, so map it to the category most of it belongs in and change the others after the import.'));
    }

    // ---------------------------------------------------------------------
    // Mint and Monarch

    private function mintOrMonarch(CsvFile $file): AppFile
    {
        $names = $file->columnNames();

        if (in_array('Transaction Type', $names, true) && in_array('Original Description', $names, true)) {
            return $this->mint($file);
        }

        if (in_array('Merchant', $names, true) && in_array('Original Statement', $names, true)) {
            return $this->monarch($file);
        }

        throw new ImportFileException('This doesn\'t look like a Mint or Monarch transactions export: Mint\'s has a Transaction Type column and Monarch\'s a Merchant column, and this file has neither. If it came from your bank, choose "Your bank or card".');
    }

    private function mint(CsvFile $file): AppFile
    {
        $cell = $this->columns($file, ['Date', 'Description', 'Original Description', 'Amount', 'Transaction Type', 'Category', 'Account Name', 'Notes'], 'a Mint transactions export');
        $names = $file->columnNames();
        $rows = [];
        $accounts = [];

        foreach ($file->dataRows() as $line => $cells) {
            $get = fn (string $column): string => $cell($cells, $column);
            $category = $get('Category');
            $description = $get('Description');
            $transfer = strcasecmp($category, 'Transfer') === 0 ? (trim((string) preg_replace('/^transfer (to|from)\s+/i', '', $description)) ?: null) : null;
            $account = $get('Account Name');
            $accounts[$account] = true;
            [$date, $problem] = self::monthFirst($get('Date'), false);
            $amount = null;

            if ($problem === null) {
                [$amount, $problem] = self::amount($get('Amount'));
                $type = strtolower($get('Transaction Type'));

                if ($problem === null && ! in_array($type, ['debit', 'credit'], true)) {
                    $problem = "The Transaction Type is \"{$get('Transaction Type')}\", not debit or credit, so it is not clear which way the money went.";
                }

                $amount = $problem === null ? ($type === 'debit' ? $amount->abs()->negated() : $amount->abs()) : null;
            }

            $bank = $get('Original Description') !== '' ? $get('Original Description') : $description;
            $rows[] = new StatementRow($line, $date, $amount, $bank === '' ? '(no description)' : $bank, self::blank($get('Notes')), null, self::raw($names, $cells), $problem, null,
                new AppRow($description === '' ? null : $description, $transfer !== null || strcasecmp($category, 'Transfer') === 0 || $category === '' ? null : $category, null, $transfer, $account === '' ? null : $account));
        }

        return new AppFile(AppSource::MINT_MONARCH, 'Mint transactions export', 'Mint', $rows, array_keys(array_filter($accounts, static fn ($v, $k): bool => $k !== '', ARRAY_FILTER_USE_BOTH)), [
            'Date' => 'Date, month/day/year',
            'Payee' => 'Description (the bank\'s text: Original Description)',
            'Amount' => 'Amount, with Transaction Type debit (out) or credit (in)',
            'Category' => 'Category',
            'Memo' => 'Notes',
        ], $this->readNotes($rows));
    }

    private function monarch(CsvFile $file): AppFile
    {
        $cell = $this->columns($file, ['Date', 'Merchant', 'Category', 'Account', 'Original Statement', 'Notes', 'Amount'], 'a Monarch transactions export');
        $names = $file->columnNames();
        $rows = [];
        $accounts = [];

        foreach ($file->dataRows() as $line => $cells) {
            $get = fn (string $column): string => $cell($cells, $column);
            $category = $get('Category');
            $merchant = $get('Merchant');
            $transfer = strcasecmp($category, 'Transfer') === 0 ? ($merchant === '' ? null : $merchant) : null;
            $account = $get('Account');
            $accounts[$account] = true;
            $text = $get('Date');
            $date = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
            $problem = $date === null ? "\"{$text}\" is not a date written as year-month-day, like the other dates." : null;
            $amount = null;

            if ($problem === null) {
                [$amount, $problem] = self::amount($get('Amount'));
            }

            $bank = $get('Original Statement') !== '' ? $get('Original Statement') : $merchant;
            $rows[] = new StatementRow($line, $date, $amount, $bank === '' ? '(no description)' : $bank, self::blank($get('Notes')), null, self::raw($names, $cells), $problem, null,
                new AppRow($merchant === '' ? null : $merchant, strcasecmp($category, 'Transfer') === 0 || $category === '' ? null : $category, null, $transfer, $account === '' ? null : $account));
        }

        return new AppFile(AppSource::MINT_MONARCH, 'Monarch transactions export', 'Monarch', $rows, array_keys(array_filter($accounts, static fn ($v, $k): bool => $k !== '', ARRAY_FILTER_USE_BOTH)), [
            'Date' => 'Date, year-month-day',
            'Payee' => 'Merchant (the bank\'s text: Original Statement)',
            'Amount' => 'Amount, minus for money out',
            'Category' => 'Category',
            'Memo' => 'Notes',
        ], $this->readNotes($rows));
    }

    // ---------------------------------------------------------------------
    // Keep's own export

    private function keep(CsvFile $file): AppFile
    {
        $cell = $this->columns($file, TransactionCsv::HEADER, 'Keep\'s transaction export');
        $names = $file->columnNames();
        $rows = [];
        $accounts = [];
        $groups = [];

        // One transaction per id; its split lines (numbered) put back together.
        foreach ($file->dataRows() as $line => $cells) {
            $get = fn (string $column): string => self::unguarded($cell($cells, $column));
            $id = $get('Transaction id');
            $key = $id === '' ? 'line-'.$line : 'id-'.$id;
            $groups[$key][] = ['line' => $line, 'get' => $get, 'cells' => $cells];
        }

        foreach ($groups as $group) {
            $first = $group[0];
            $get = $first['get'];
            $account = $get('Account');
            $accounts[$account] = true;
            [$date, $problem] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('Date')) === 1 ? [$get('Date'), null] : [null, "\"{$get('Date')}\" is not a date written as year-month-day."];
            $lines = null;
            $amount = null;

            if ($problem === null && (count($group) > 1 || $get('Split line') !== '')) {
                $lines = [];

                foreach ($group as $part) {
                    [$lineAmount, $problem] = self::amount($part['get']('Amount'));

                    if ($problem !== null) {
                        break;
                    }

                    $lines[] = ['source' => self::blank($part['get']('Category')), 'amount' => $lineAmount, 'memo' => self::blank($part['get']('Memo'))];
                }

                $amount = $problem === null ? Money::sum(array_column($lines, 'amount')) : null;
                $lines = $problem === null && count($lines) > 1 ? $lines : null;
            } elseif ($problem === null) {
                [$amount, $problem] = self::amount($get('Amount'));
            }

            $transfer = self::blank($get('Transfer account'));
            $payee = $get('Payee');
            $bank = $get('Bank text');
            $memo = self::blank($get('Memo'));

            // A split line's memo is its own, or the transaction's when it had none (W7): the first line's is the transaction's.
            if ($lines !== null) {
                $lines = array_map(static fn (array $l): array => ['memo' => $l['memo'] === $memo ? null : $l['memo']] + $l, $lines);
            }
            $rows[] = new StatementRow($first['line'], $date, $amount, $bank !== '' ? $bank : ($payee === '' ? '(no description)' : $payee), $memo, self::blank($get('Bank id')), self::raw($names, $first['cells']), $problem, null,
                new AppRow($payee === '' ? null : $payee, $transfer !== null || $lines !== null ? null : self::blank($get('Category')), $lines, $transfer, $account === '' ? null : $account));
        }

        return new AppFile(AppSource::KEEP, 'Anvil Keep transaction export', 'Keep', $rows, array_keys(array_filter($accounts, static fn ($v, $k): bool => $k !== '', ARRAY_FILTER_USE_BOTH)), [
            'Date' => 'Date, year-month-day',
            'Payee' => 'Payee (the bank\'s text: Bank text)',
            'Amount' => 'Amount, minus for money out',
            'Category' => 'Category',
            'Memo' => 'Memo',
        ], array_merge($this->readNotes($rows), ['Each statement\'s reconciled mark is not imported: reconcile the account again in this install.']));
    }

    // ---------------------------------------------------------------------
    // QIF

    private function qif(string $bytes, bool $dayFirst): AppFile
    {
        [$text] = TextEncoding::decode($bytes);
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $rows = [];
        $current = [];
        $raw = [];
        $type = null;
        $account = null;
        $inAccount = false;
        $number = 0;
        $short = 0;
        $records = 0;

        foreach ($lines as $line) {
            $line = rtrim($line);

            if ($line === '') {
                continue;
            }

            if ($line[0] === '!') {
                if (preg_match('/^!Type:(.+)$/i', $line, $m) === 1) {
                    $type = trim($m[1]);
                    $inAccount = false;
                } elseif (preg_match('/^!Account/i', $line) === 1) {
                    $inAccount = true;
                }

                continue;
            }

            $code = $line[0];
            $value = trim(substr($line, 1));

            if ($inAccount) {
                if ($code === 'N') {
                    $account = $value;
                } elseif ($code === '^') {
                    $inAccount = false;
                }

                continue;
            }

            $raw[] = $line;

            if ($code === '^') {
                if ($current !== []) {
                    $rows[] = $this->qifRow(++$number, $current, implode("\n", $raw), $dayFirst, $account, $short);
                    $records++;
                }

                $current = [];
                $raw = [];

                continue;
            }

            if ($code === 'S') {
                $current['S'][] = ['source' => $value, 'memo' => null, 'amount' => null];
            } elseif ($code === 'E' && isset($current['S'])) {
                $current['S'][count($current['S']) - 1]['memo'] = $value === '' ? null : $value;
            } elseif ($code === '$' && isset($current['S'])) {
                $current['S'][count($current['S']) - 1]['amount'] = $value;
            } else {
                $current[$code] = $value;
            }
        }

        if ($current !== []) {
            $rows[] = $this->qifRow(++$number, $current, implode("\n", $raw), $dayFirst, $account, $short);
        }

        if ($rows === [] || ($type === null && $records === 0)) {
            throw new ImportFileException('This is not a QIF file Keep can read: it has no transactions, each starting with a D line and ending with ^.');
        }

        if ($type !== null && in_array(strtolower($type), ['invst', 'memorized', 'cat', 'class', 'prices'], true)) {
            throw new ImportFileException("This QIF file holds \"{$type}\", not a bank, card or cash account's transactions. Export the account's register instead.");
        }

        $dateNote = ($dayFirst ? 'Day first: 01/09/2025 is September 1.' : 'Month first: 09/01/2025 is September 1.')
            .($short > 0 ? ' '.($short === 1 ? 'One date is' : $short.' dates are').' Quicken\'s short form, like 9/15\'25, read as 2025.' : '');

        return new AppFile(AppSource::QIF, 'QIF, type '.($type ?? 'not given'), 'QIF', $rows, $account === null ? [] : [$account], [
            'Date' => 'D',
            'Payee' => 'P',
            'Amount' => 'T',
            'Category' => 'L, and S for a split\'s lines',
            'Memo' => 'M',
        ], $this->readNotes($rows), $dateNote);
    }

    /** @param array<string, mixed> $r */
    private function qifRow(int $number, array $r, string $raw, bool $dayFirst, ?string $account, int &$short): StatementRow
    {
        $text = (string) ($r['D'] ?? '');
        [$date, $problem, $isShort] = self::qifDate($text, $dayFirst);
        $short += $isShort ? 1 : 0;
        $amount = null;

        if ($problem === null) {
            [$amount, $problem] = self::amount((string) ($r['T'] ?? $r['U'] ?? ''));
        }

        $category = isset($r['L']) && $r['L'] !== '' ? (string) $r['L'] : null;
        $transfer = $category !== null && preg_match('/^\[(.+)\]$/', $category, $m) === 1 ? trim($m[1]) : null;
        $lines = null;

        if ($problem === null && isset($r['S'])) {
            $lines = [];

            foreach ($r['S'] as $split) {
                [$lineAmount, $problem] = self::amount((string) ($split['amount'] ?? ''));

                if ($problem !== null) {
                    $problem = 'A split line: '.$problem;
                    break;
                }

                $source = $split['source'] === '' || preg_match('/^\[.*\]$/', (string) $split['source']) === 1 ? null : $split['source'];
                $lines[] = ['source' => $source, 'amount' => $lineAmount, 'memo' => $split['memo']];
            }

            if ($problem === null && ! Money::sum(array_column($lines, 'amount'))->equals($amount)) {
                $problem = 'Its split lines add up to '.Money::sum(array_column($lines, 'amount'))->formatSigned().', not '.$amount->formatSigned().'.';
            }

            $lines = $problem === null ? $lines : null;
            $amount = $problem === null ? $amount : null;
        }

        $payee = isset($r['P']) && $r['P'] !== '' ? (string) $r['P'] : null;

        return new StatementRow($number, $date, $amount, $payee ?? '(no description)', isset($r['M']) && $r['M'] !== '' ? (string) $r['M'] : null, null, $raw, $problem, null,
            new AppRow($payee, $transfer !== null || $lines !== null ? null : $category, $lines, $transfer, $account));
    }

    /**
     * A QIF date: 09/01/2025, 9/1/25, 09-01-2025, Quicken's 9/15'25 and
     * 9/ 5'25, month first unless you say day first.
     *
     * @return array{0: string|null, 1: string|null, 2: bool}
     */
    private static function qifDate(string $text, bool $dayFirst): array
    {
        $clean = str_replace(' ', '', $text);

        if (preg_match("~^(\d{1,2})[/.-](\d{1,2})(['/.-])(\d{2}|\d{4})$~", $clean, $m) !== 1) {
            return [null, $text === '' ? 'There is no date.' : "\"{$text}\" is not a date Keep can read.", false];
        }

        [$first, $second] = [(int) $m[1], (int) $m[2]];
        [$month, $day] = $dayFirst ? [$second, $first] : [$first, $second];
        $year = (int) $m[4];

        if (strlen($m[4]) === 2) {
            // Quicken's apostrophe marks the 2000s; otherwise two digits are this century up to 69.
            $year += $m[3] === "'" || $year < 70 ? 2000 : 1900;
        }

        if (! checkdate($month, $day, $year)) {
            return [null, "The date {$text} is not a real date.", false];
        }

        return [sprintf('%04d-%02d-%02d', $year, $month, $day), null, $m[3] === "'"];
    }

    // ---------------------------------------------------------------------

    /**
     * The function that reads a named column of a row, after checking the
     * file has every column the format needs.
     *
     * @param  list<string>  $required
     * @return callable(list<string>, string): string
     */
    private function columns(CsvFile $file, array $required, string $what): callable
    {
        $names = $file->columnNames();
        $missing = array_values(array_diff($required, $names));

        if ($file->headerRow() === null || $missing !== []) {
            throw new ImportFileException(sprintf('This doesn\'t look like %s: it has no %s %s. Check that it is the right file, or import it as a bank file and choose its columns.', $what, implode(', ', $missing === [] ? $required : $missing), count($missing) === 1 ? 'column' : 'columns'));
        }

        $index = array_flip($names);

        return static fn (array $cells, string $column): string => isset($index[$column]) ? trim((string) ($cells[$index[$column]] ?? '')) : '';
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function monthFirst(string $text, bool $dayFirst): array
    {
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $text, $m) !== 1) {
            return [null, $text === '' ? 'There is no date.' : "\"{$text}\" is not a date written as month/day/year, like the other dates."];
        }

        [$month, $day] = $dayFirst ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]];

        return checkdate($month, $day, (int) $m[3]) ? [sprintf('%04d-%02d-%02d', (int) $m[3], $month, $day), null] : [null, "The date {$text} is not a real date."];
    }

    /** @return array{0: Money|null, 1: string|null} */
    private static function amount(string $text): array
    {
        if (trim($text) === '') {
            return [null, 'There is no amount.'];
        }

        try {
            $amount = AmountParser::parse($text, '.');
        } catch (AmountException $e) {
            return [null, $e->getMessage()];
        }

        return $amount->isZero() ? [null, 'The amount is '.$amount->plain().', so it changes nothing.'] : [$amount, null];
    }

    /** @return array{0: Money|null, 1: string|null} */
    private static function inMinusOut(string $in, string $out): array
    {
        try {
            $inflow = trim($in) === '' ? Money::zero() : AmountParser::parse($in, '.');
            $outflow = trim($out) === '' ? Money::zero() : AmountParser::parse($out, '.');
        } catch (AmountException $e) {
            return [null, $e->getMessage()];
        }

        $amount = $inflow->abs()->minus($outflow->abs());

        return $amount->isZero() ? [null, 'Both Inflow and Outflow are zero, so it changes nothing.'] : [$amount, null];
    }

    /** A text cell from Keep's export, without the apostrophe written in front to keep a spreadsheet from running it. */
    private static function unguarded(string $text): string
    {
        return preg_match("/^'[=+\\-@\t\r]/", $text) === 1 ? substr($text, 1) : $text;
    }

    private static function blank(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $cells
     */
    private static function raw(array $names, array $cells): string
    {
        $raw = [];

        foreach ($names as $i => $name) {
            $raw[$name] = (string) ($cells[$i] ?? '');
        }

        return json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function cells(string $line): array
    {
        return array_map('trim', str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line, ',', '"', ''));
    }

    /**
     * @param  list<StatementRow>  $rows
     * @return list<string>
     */
    private function readNotes(array $rows, ?string $extra = null): array
    {
        $notes = [];
        $transfers = count(array_filter($rows, static fn (StatementRow $r): bool => $r->app?->transferTo !== null));
        $splits = count(array_filter($rows, static fn (StatementRow $r): bool => $r->app?->lines !== null));

        if ($splits > 0) {
            $notes[] = sprintf('%s split in the file: %s in as one transaction with %s lines.', $splits === 1 ? 'One transaction is' : $splits.' transactions are', $splits === 1 ? 'it comes' : 'each comes', $splits === 1 ? 'its' : 'their');
        }

        if ($transfers > 0) {
            $notes[] = sprintf('%s a transfer in the file: %s in with no category, and Keep offers to mark %s as a transfer when one of your accounts has that name.', $transfers === 1 ? 'One row is' : $transfers.' rows are', $transfers === 1 ? 'it comes' : 'they come', $transfers === 1 ? 'it' : 'each');
        }

        if ($extra !== null) {
            $notes[] = $extra;
        }

        return $notes;
    }
}
