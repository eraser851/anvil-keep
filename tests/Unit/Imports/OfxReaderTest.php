<?php

namespace Tests\Unit\Imports;

use App\Imports\ImportFileException;
use App\Imports\Ofx\OfxAccountRef;
use App\Imports\Ofx\OfxDate;
use App\Imports\Ofx\OfxFile;
use App\Imports\Ofx\OfxReader;
use App\Imports\StatementRow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The OFX and QFX reader on each sample file in tests/fixtures/imports.
 */
class OfxReaderTest extends TestCase
{
    private function read(string $name): OfxFile
    {
        return (new OfxReader)->read((string) file_get_contents(base_path('tests/fixtures/imports/'.$name)));
    }

    /**
     * @param  list<StatementRow>  $rows
     * @return list<array{int, string|null, string|null, string|null, string|null}>
     */
    private function rows(array $rows): array
    {
        return array_map(static fn (StatementRow $r): array => [$r->line, $r->date, $r->amount?->toPlainString(), $r->fitid, $r->bankText], $rows);
    }

    public function test_a_qfx_file_with_a_card_and_a_savings_account(): void
    {
        $file = $this->read('lakeshore-oct-2026.qfx');

        $this->assertSame('102', $file->version);
        $this->assertSame('OFX 1.02', $file->versionLabel());
        $this->assertTrue($file->isQfx);
        $this->assertSame('Lakeshore Bank', $file->institutionName);
        $this->assertSame('5571', $file->institutionId);
        $this->assertCount(2, $file->statements);

        [$card, $savings] = $file->statements;

        $this->assertSame(OfxAccountRef::CARD, $card->account->statementKind);
        $this->assertSame('7741', $card->account->lastFour());
        $this->assertSame('USD', $card->currency);
        $this->assertSame(['2026-09-25', '2026-10-23'], [$card->startDate, $card->endDate]);
        $this->assertSame(['-1284.57', '2026-10-23'], [$card->ledgerBalance->toPlainString(), $card->ledgerDate]);
        $this->assertCount(18, $card->rows);
        $this->assertSame([5, '2026-10-02', '-412.60', '202610020355711001', 'DELTA AIR 0062312345678'], $this->rows($card->rows)[4]);
        $this->assertSame([16, '2026-10-21', '500.00', '202610210355711012', 'PAYMENT THANK YOU'], $this->rows($card->rows)[15]);

        $this->assertSame(OfxAccountRef::BANK, $savings->account->statementKind);
        $this->assertSame('SAVINGS', $savings->account->accountType);
        $this->assertSame('999000123', $savings->account->bankId);
        $this->assertSame('1186', $savings->account->lastFour());
        $this->assertSame([[19, '2026-09-30', '10.87', '202609300355720001', 'INTEREST PAID'], [20, '2026-10-15', '11.04', '202610150355720002', 'INTEREST PAID']], $this->rows($savings->rows));
        $this->assertSame('8005.12', $savings->ledgerBalance->toPlainString());
    }

    public function test_the_bank_ids_are_remembered_by_a_hash_never_the_full_number(): void
    {
        $card = $this->read('lakeshore-oct-2026.qfx')->statements[0]->account;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $card->key());
        $this->assertStringNotContainsString('9999000011117741', $card->key());
        $this->assertSame($card->key(), $this->read('lakeshore-sep-2026.qfx')->statements[0]->account->key());
        $this->assertNotSame($card->key(), $this->read('lakeshore-oct-2026.qfx')->statements[1]->account->key());
    }

    public function test_an_ofx_2_xml_file(): void
    {
        $file = $this->read('old-mill-checking-2.2.ofx');
        $statement = $file->statements[0];

        $this->assertSame('220', $file->version);
        $this->assertSame('OFX 2.2.0', $file->versionLabel());
        $this->assertFalse($file->isQfx);
        $this->assertSame(['Old Mill Bank', '8810'], [$file->institutionName, $file->institutionId]);
        $this->assertSame('CHECKING', $statement->account->accountType);
        $this->assertSame('0375', $statement->account->lastFour());
        $this->assertSame(['2845.84', '2026-10-23'], [$statement->ledgerBalance->toPlainString(), $statement->ledgerDate]);

        $this->assertSame([
            // XML escapes are read, and the posted date wins over the user's date.
            [1, '2026-10-01', '1250.00', 'OM20261001A1', 'RIVERBEND & SONS PAYROLL'],
            // The name inside PAYEE, and a date in a zone ahead of GMT stays the day written.
            [2, '2026-10-03', '-42.17', 'OM20261003B7', 'CORNER MARKET <DOWNTOWN>'],
            // A check with no name.
            [3, '2026-10-07', '-150.00', 'OM20261007C2', 'Check 2051'],
            // No FITID.
            [4, '2026-10-12', '-9.99', null, 'STREAMBOX MONTHLY'],
            // An empty name: the memo is the bank's text.
            [5, '2026-10-15', '-3.00', 'OM20261015F1', 'Paper statement fee'],
            [6, '2026-10-20', '-200.00', 'OM20261020X9', 'TRANSFER TO SAV 9032'],
        ], $this->rows($statement->rows));
        $this->assertSame('Direct deposit', $statement->rows[0]->memo);
        $this->assertContains('1 transaction has no bank id, so it is checked for duplicates by date, amount and description instead.', $statement->notes);
    }

    public function test_an_ofx_1_file_with_the_quirks_of_real_banks(): void
    {
        $file = $this->read('summit-hsa-quirks.ofx');
        $statement = $file->statements[0];
        $rows = $statement->rows;

        $this->assertSame('Windows-1252', $file->encoding);
        $this->assertSame('Summit Health Bank', $file->institutionName);
        $this->assertSame('6610', $statement->account->lastFour());
        $this->assertContains('The file left 1 group of details open; Keep closed it where the next one began.', $file->notes);

        $this->assertSame([
            [1, '2026-10-01', '45.00', 'S1001', 'EMPLOYER HSA CONTRIBUTION'],
            [2, '2026-10-02', '-1234.56', 'S1002', 'VALLEY ORTHO CLINIC'],
            [3, '2026-10-03', '-0.99', 'S1003', 'CAFÉ PHARMACY & SUPPLY'],
            [4, '2026-10-04', '-12.50', 'S1004', 'PG&E HEALTH KIOSK'],
            [5, '2026-10-05', '-20.00', 'S1005', 'VISION CENTER COPAY'],
            [6, '2026-10-05', '-20.00', 'S1005', 'VISION CENTER COPAY'],
            [7, '2026-10-06', '-8.00', 'S1006', 'LAB FEE'],
            [8, '2026-10-07', '-15.00', 'S1006#2', 'PARKING AT CLINIC'],
        ], $this->rows(array_slice($rows, 0, 8)));

        $this->assertSame('Braces, first payment', $rows[1]->memo);
        $this->assertSame(5, $rows[5]->repeatOf);
        $this->assertNull($rows[4]->repeatOf);

        $problems = array_map(static fn (StatementRow $r): ?string => $r->problem, $rows);
        $this->assertSame('The date 20261032 is not a real date.', $problems[8]);
        $this->assertSame('The amount is 0.00, so it changes nothing.', $problems[9]);
        $this->assertSame('There is no amount.', $problems[10]);
        $this->assertStringContainsString('correction that removes an earlier transaction', (string) $problems[13]);

        // An empty NAME with a MEMO, and a check with no name at all.
        $this->assertSame([12, '2026-10-10', '-6.25', 'S1010', 'ONLINE PHARMACY ORDER 5521'], $this->rows($rows)[11]);
        $this->assertSame([13, '2026-10-11', '-60.00', 'S1011', 'Check 311'], $this->rows($rows)[12]);

        $this->assertContains('1 date has a time zone Keep could not read; the day as written was used.', $statement->notes);
        $this->assertContains('The bank used the same id for 2 different transactions; Keep numbered the later ones so each is kept apart.', $statement->notes);
    }

    public function test_a_card_file_with_the_signs_the_wrong_way_round_is_turned_round(): void
    {
        $statement = $this->read('pinecrest-reversed-signs.qfx')->statements[0];

        $this->assertSame(['-22.10', '-14.30', '100.00', '-8.49'], array_map(static fn (StatementRow $r): string => $r->amount->toPlainString(), $statement->rows));
        $this->assertSame('-412.30', $statement->ledgerBalance->toPlainString());
        $this->assertStringContainsString('Keep reversed the signs', implode(' ', $statement->notes));
    }

    public function test_a_statement_in_another_currency_and_a_failed_one(): void
    {
        $file = $this->read('mixed-currency-and-failed.ofx');

        $this->assertSame('151', $file->version);
        $this->assertCount(2, $file->statements);
        $this->assertStringContainsString('in CAD, and Keep keeps this install\'s money in USD', (string) $file->statements[0]->error);
        $this->assertNull($file->statements[1]->error);
        $this->assertSame('3.21', $file->statements[1]->rows[0]->amount->toPlainString());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        return [
            'a sign-in page saved as .ofx' => ['refused-sign-in-page.ofx', 'This file is a web page, not a statement.'],
            'a failed sign-on' => ['refused-signon-error.ofx', 'The bank says the download failed (code 15500: Signon invalid).'],
            'an investment account' => ['refused-investment.ofx', 'This file holds an investment account.'],
            'a CSV file' => ['northfield-checking-oct-2026.csv', 'This is not an OFX or QFX file'],
        ];
    }

    #[DataProvider('refused')]
    public function test_files_that_cannot_be_imported_are_refused_with_the_reason(string $name, string $reason): void
    {
        try {
            $this->read($name);
            $this->fail("{$name} was read.");
        } catch (ImportFileException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function test_a_file_without_a_header_is_read_from_its_ofx_section(): void
    {
        $text = '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>USD<BANKACCTFROM><BANKID>1<ACCTID>12345678<ACCTTYPE>CHECKING</BANKACCTFROM>'
            .'<BANKTRANLIST><STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261001<TRNAMT>-1.00<FITID>A<NAME>X</STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
        $file = (new OfxReader)->read($text);

        $this->assertNull($file->version);
        $this->assertContains('The file has no OFX header. Keep read it from its <OFX> section.', $file->notes);
        $this->assertSame('-1.00', $file->statements[0]->rows[0]->amount->toPlainString());
    }

    /**
     * @return array<string, array{string, string|null, string|null}>
     */
    public static function dates(): array
    {
        return [
            'a day' => ['20261003', '2026-10-03', null],
            'with a time' => ['20261003120000', '2026-10-03', null],
            'with milliseconds' => ['20261003120000.000', '2026-10-03', null],
            'behind GMT' => ['20261003000000.000[-5:EST]', '2026-10-03', null],
            'ahead of GMT, with a fraction' => ['20261003230000[+5.30:IST]', '2026-10-03', null],
            'GMT' => ['20261003[0:GMT]', '2026-10-03', null],
            'not a real day' => ['20261032', null, 'The date 20261032 is not a real date.'],
            'not a date' => ['Oct 3', null, 'The date Oct 3 is not written the way OFX dates are (YYYYMMDD).'],
            'not a real time' => ['20261003250000', null, 'The time in 20261003250000 is not a real time.'],
            'nothing' => ['', null, 'There is no date.'],
        ];
    }

    #[DataProvider('dates')]
    public function test_reads_ofx_dates_as_the_day_the_bank_wrote(string $text, ?string $day, ?string $problem): void
    {
        $this->assertSame([$day, $problem], OfxDate::parse($text));
    }

    public function test_time_zones_are_checked(): void
    {
        $this->assertTrue(OfxDate::zoneIsReadable('20261003000000.000[-5:EST]'));
        $this->assertTrue(OfxDate::zoneIsReadable('20261003[+5.30:IST]'));
        $this->assertTrue(OfxDate::zoneIsReadable('20261003'));
        $this->assertFalse(OfxDate::zoneIsReadable('20261003[EST]'));
        $this->assertFalse(OfxDate::zoneIsReadable('20261003[-15]'));
    }
}
