<?php

namespace Tests\Unit\Imports;

use App\Accounts\AccountKind;
use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\CsvFile;
use App\Imports\Csv\CsvGuess;
use App\Imports\Csv\CsvGuesser;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\CsvRows;
use App\Imports\Csv\DateFormat;
use App\Imports\ImportFileException;
use App\Imports\StatementRow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The CSV reader, the column guess and the date-format guess (KM7) on each
 * sample file in tests/fixtures/imports.
 */
class CsvReaderTest extends TestCase
{
    private function file(string $name): CsvFile
    {
        return (new CsvReader)->read((string) file_get_contents(base_path('tests/fixtures/imports/'.$name)));
    }

    private function guess(CsvFile $file, AccountKind $kind = AccountKind::Checking): CsvGuess
    {
        return (new CsvGuesser)->guess($file, $kind, 'USD');
    }

    /**
     * @param  list<StatementRow>  $rows
     * @return list<array{int, string|null, string|null, string|null, string|null}>
     */
    private function rows(array $rows): array
    {
        return array_map(static fn (StatementRow $r): array => [$r->line, $r->date, $r->amount?->toPlainString(), $r->bankText, $r->problem], $rows);
    }

    public function test_the_october_checking_file_with_debit_and_credit_columns(): void
    {
        $file = $this->file('northfield-checking-oct-2026.csv');
        $guess = $this->guess($file);
        $rows = CsvRows::read($file, $guess->columns);

        $this->assertSame('UTF-8 with a byte-order mark', $file->encoding);
        $this->assertSame(',', $file->delimiter);
        $this->assertSame(1, $file->headerRow());
        $this->assertSame(['Transaction Date', 'Posted Date', 'Description', 'Debit', 'Credit', 'Balance', 'Check Number', 'Memo'], $file->columnNames());

        $columns = $guess->columns;
        $this->assertSame(['Transaction Date', DateFormat::MonthDayYear, 'Description', 'Memo', CsvColumns::TWO, 'Debit', 'Credit'], [$columns->date, $columns->dateFormat, $columns->payee, $columns->memo, $columns->amountStyle, $columns->out, $columns->in]);
        $this->assertSame(['Posted Date', 'Balance', 'Check Number'], $columns->unused());
        $this->assertSame('The file has a Debit column for money out and a Credit column for money in.', $guess->amountReason);

        $this->assertCount(47, $rows);
        $this->assertSame([2, '2026-10-01', '3184.22', 'BRIGHTLINE LOGISTICS PAYROLL PPD', null], $this->rows($rows)[0]);
        $this->assertSame('Direct deposit', $rows[0]->memo);
        $this->assertSame([3, '2026-10-01', '-1850.00', 'MAPLE COURT APTS WEB PMT', null], $this->rows($rows)[1]);
        $this->assertSame([24, null, null, 'AMAZON MKTPL*7Q20K18M3 AMZN.COM/BILL WA', 'The date 10/32/2026 is not a real date.'], $this->rows($rows)[22]);
        $this->assertSame([38, '2026-10-19', null, 'CHECK 1043', 'Neither Debit nor Credit has an amount.'], $this->rows($rows)[36]);
        $this->assertSame([46, '2026-10-23', '18.99', 'TARGET 00012345 OAKLAND CA RETURN', null], $this->rows($rows)[44]);
    }

    public function test_a_card_file_that_writes_purchases_as_plus_amounts(): void
    {
        $file = $this->file('pinecrest-activity-2026-10-23.csv');
        $guess = $this->guess($file, AccountKind::Credit);

        $this->assertSame(CsvColumns::MINUS_IN, $guess->columns->amountStyle);
        $this->assertSame('Trans. Date', $guess->columns->date);
        $this->assertStringContainsString('most of its amounts are plus amounts', $guess->amountReason);
        $this->assertSame('Found in the file: every date fits MM/DD/YYYY, and 10/17/2026 can only be read that way.', $guess->dateReason);
        $this->assertSame([
            [2, '2026-10-23', '-5.50', 'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA', null],
            [3, '2026-10-17', '-16.25', 'PANERA BREAD #204512', null],
            [4, '2026-10-12', '-8.49', 'WALGREENS #3321', null],
            [5, '2026-10-07', '-14.30', 'LYFT *RIDE TUE 8AM', null],
            [6, '2026-10-03', '-22.10', 'SPROUTS FARMERS MKT #412 OAKLAND CA', null],
        ], $this->rows(CsvRows::read($file, $guess->columns)));

        // The same file for a checking account would read plus amounts as money in.
        $this->assertSame(CsvColumns::MINUS_OUT, $this->guess($file)->columns->amountStyle);
    }

    public function test_utf_16_with_tabs(): void
    {
        $file = $this->file('old-mill-utf16-tabs.csv');
        $rows = CsvRows::read($file, $this->guess($file)->columns);

        $this->assertSame('UTF-16 (little-endian)', $file->encoding);
        $this->assertSame("\t", $file->delimiter);
        $this->assertSame('The cells are separated by tabs.', $file->delimiterReason);
        $this->assertSame([4, '2026-10-12', '-8.40', 'CAFÉ DEL SOL', null], $this->rows($rows)[2]);
    }

    public function test_account_details_above_the_columns_and_a_totals_row_below(): void
    {
        $file = $this->file('northfield-preamble-and-totals.csv');
        $guess = $this->guess($file);
        $rows = CsvRows::read($file, $guess->columns);

        $this->assertSame(5, $file->headerRow());
        $this->assertSame(3, $file->preambleRows());
        $this->assertSame(['Date', 'Description', 'Amount', 'Running Bal.'], $file->columnNames());
        $this->assertSame([
            [6, '2026-10-01', '3184.22', 'BRIGHTLINE LOGISTICS PAYROLL PPD', null],
            [7, '2026-10-02', '-86.43', 'TRADER JOE S #552 OAKLAND CA', null],
            [8, '2026-10-03', '-48.10', 'SHELL OIL 57442 OAKLAND CA', null],
            // A quoted description with a comma, quotes and a line break; CR is money in.
            [9, '2026-10-04', '12.00', 'REFUND, "DAMAGED" ITEM ORDER 7741', null],
            [10, '2026-10-05', '-15.49', 'NETFLIX.COM LOS GATOS CA', null],
            [11, '2026-10-06', '-112.07', 'PG&E WEB ONLINE PMT', null],
            // The totals row is not dropped: it is shown as not read.
            [13, null, null, '(no description)', '"Total" is not a date written as MM/DD/YYYY, like the other dates.'],
        ], $this->rows($rows));
    }

    public function test_a_file_without_column_names(): void
    {
        $file = $this->file('northfield-no-header.csv');
        $guess = $this->guess($file);

        $this->assertNull($file->headerRow());
        $this->assertFalse($guess->columns->hasHeader);
        $this->assertSame(['Column 1', 'Column 5', 'Column 2', CsvColumns::MINUS_OUT], [$guess->columns->date, $guess->columns->payee, $guess->columns->amount, $guess->columns->amountStyle]);
        $this->assertStringContainsString('no column names', $guess->columnsReason);
        $this->assertSame([1, '2026-10-03', '-48.10', 'SHELL OIL 57442 OAKLAND CA', null], $this->rows(CsvRows::read($file, $guess->columns))[0]);
    }

    public function test_semicolons_days_first_and_a_decimal_comma_in_windows_1252(): void
    {
        $file = $this->file('lakeshore-semicolons-days-first.csv');
        $guess = $this->guess($file);

        $this->assertSame('Windows-1252', $file->encoding);
        $this->assertSame(';', $file->delimiter);
        $this->assertSame(DateFormat::DayMonthYear, $guess->columns->dateFormat);
        $this->assertSame('Found in the file: every date fits DD/MM/YYYY, and 24/10/2026 can only be read that way.', $guess->dateReason);
        $this->assertSame(',', $guess->columns->decimalMark);
        $this->assertSame([
            [2, '2026-10-01', '-4.50', 'CAFÉ OLIVIA', null],
            [3, '2026-10-13', '-212.00', 'HÔTEL DU LAC', null],
            [4, '2026-10-24', '18.99', 'REMBOURSEMENT', null],
        ], $this->rows(CsvRows::read($file, $guess->columns)));
    }

    public function test_two_digit_years_and_spreadsheet_style_cells(): void
    {
        $file = $this->file('pinecrest-two-digit-years.csv');
        $guess = $this->guess($file);
        $rows = CsvRows::read($file, $guess->columns);

        $this->assertSame(DateFormat::MonthDayShortYear, $guess->columns->dateFormat);
        $this->assertSame('000412', $rows[0]->memo);
        $this->assertSame([4, '2026-10-20', '100.00', 'PAYMENT - THANK YOU', null], $this->rows($rows)[2]);
    }

    /**
     * @return array<string, array{list<string>, DateFormat, string}>
     */
    public static function dateGuesses(): array
    {
        return [
            'a first number above 12 means DD/MM' => [['03/10/2026', '24/10/2026'], DateFormat::DayMonthYear, 'and 24/10/2026 can only be read that way'],
            'a four-digit start means YYYY-MM-DD' => [['2026-10-03', '2026-10-24'], DateFormat::YearMonthDay, 'starts with a four-digit year'],
            'both fit: MM/DD on a US-dollar install' => [['03/10/2026', '04/10/2026'], DateFormat::MonthDayYear, 'fits both MM/DD/YYYY and DD/MM/YYYY, so Keep chose MM/DD/YYYY'],
            'month names' => [['Oct 3, 2026', '24-Oct-2026'], DateFormat::Named, 'names the month'],
            'a time after the date' => [['10/03/2026 12:00:00 AM', '10/24/2026 12:00:00 AM'], DateFormat::MonthDayYear, 'and 10/24/2026 can only be read that way'],
            'compact' => [['20261003', '20261024'], DateFormat::Compact, 'fits YYYYMMDD'],
            'nothing readable' => [['soon', 'later'], DateFormat::MonthDayYear, 'could not read any date'],
        ];
    }

    /** @param list<string> $dates */
    #[DataProvider('dateGuesses')]
    public function test_the_date_format_is_guessed_with_a_reason(array $dates, DateFormat $format, string $reason): void
    {
        [$guessed, $why] = DateFormat::guess($dates, 'USD');

        $this->assertSame($format, $guessed);
        $this->assertStringContainsString($reason, $why);
    }

    public function test_when_both_fit_another_currency_reads_days_first(): void
    {
        [$format, $why] = DateFormat::guess(['03/10/2026', '04/10/2026'], 'EUR');

        $this->assertSame(DateFormat::DayMonthYear, $format);
        $this->assertStringContainsString('the usual way outside the US', $why);
    }

    public function test_an_ofx_file_or_an_empty_file_is_not_read_as_csv(): void
    {
        foreach (['lakeshore-oct-2026.qfx' => 'This is not a CSV file.', 'empty.csv' => 'This file is empty.'] as $name => $reason) {
            try {
                (new CsvReader)->read($name === 'empty.csv' ? "\r\n" : (string) file_get_contents(base_path('tests/fixtures/imports/'.$name)));
                $this->fail("{$name} was read as CSV.");
            } catch (ImportFileException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function test_both_amount_columns_filled_is_not_read(): void
    {
        $file = (new CsvReader)->read("Date,Description,Debit,Credit\n10/03/2026,ODD ROW,5.00,6.00\n10/04/2026,FINE ROW,5.00,\n");
        $rows = CsvRows::read($file, $this->guess($file)->columns);

        $this->assertSame('Both Debit and Credit have an amount, so it is not clear which way the money went.', $rows[0]->problem);
        $this->assertSame('-5.00', $rows[1]->amount->toPlainString());
    }
}
