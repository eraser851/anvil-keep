<?php

namespace Tests\Feature\Taxes;

use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\TaxDocument;
use App\Models\TaxPackage;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Taxes\PackageData;
use App\Taxes\PackageMaker;
use App\Transactions\TransactionService;
use App\Vault\Vault;
use App\Vault\VaultException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheTaxYear;
use Tests\Support\PdfText;
use Tests\TestCase;
use ZipArchive;

/**
 * Keep 0.6, step 9, the year-end package against the fixture (KEEP_0.6_PLAN.md
 * section F and "Done when"; HouseholdTax/expected.json "package"): the ZIP's
 * files are the manifest's; every CSV has the rows expected.json lists, field
 * by field, each naming a transaction, split line, hand-typed record or sale
 * that exists, with the same date and amount; every total the PDF shows is
 * the sum of the `amount` of the CSV rows whose references it names, and the
 * expected figure, to the cent, for 2025, 2026 and 2027; the documents go in
 * decrypted only if ticked; a document that can't be opened stops it with
 * nothing sent; a change after a package is listed as changed since.
 */
class HouseholdTaxPackageTest extends TestCase
{
    use BuildsTheTaxYear;
    use ParsesHtml;
    use RunsOnEngines;

    private const SECTIONS = ['tags', 'charitable', 'medical', 'payments', 'gains', 'income'];

    /** @return array<string, string> the ZIP's files by name, in order */
    private function makePackage(int $year, array $sections = self::SECTIONS, bool $documents = false): array
    {
        $fields = ['year' => $year, 'sections' => $sections];

        if ($documents) {
            $fields['documents'] = '1';
        }

        $response = $this->post(route('taxes.package.make'), $fields)->assertOk();
        $response->assertHeader('Content-Type', 'application/zip');
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString('tax-package-'.$year.'.zip', (string) $response->headers->get('Content-Disposition'));

        return $this->unzip($response->streamedContent());
    }

    /**
     * The PDF read as a person reads it, from its own text: every page says
     * "page N of {total}" with the real total, carries the whole disclaimer
     * with its full stops in its footer, prints its heading once (a table's
     * caption doesn't repeat it), and has no stray space before a colon.
     *
     * @param  list<string>  $headings  each page's heading, when known
     * @return list<string> each page's text, its lines joined by spaces
     */
    private function assertReadablePdf(string $pdf, int $pages, array $headings = []): array
    {
        $read = PdfText::pages($pdf);
        $this->assertCount($pages, $read);
        $texts = [];

        foreach ($read as $i => $lines) {
            $n = $i + 1;
            $text = preg_replace('/\s+/u', ' ', implode(' ', $lines));
            $this->assertStringContainsString("page {$n} of {$pages}", $text, "page {$n}'s running line");
            $this->assertStringNotContainsString(' of 0', $text);
            $this->assertSame(2, substr_count($text, PackageMaker::DISCLAIMER) + ($n === 1 ? 0 : 1), "page {$n} carries the whole disclaimer, full stops and all".($n === 1 ? ', in its box and its footer' : ', in its footer'));
            $this->assertDoesNotMatchRegularExpression('/\s:/u', $text, "page {$n} has a space before a colon");

            if (isset($headings[$i])) {
                $this->assertSame(1, count(array_filter($lines, static fn (string $line): bool => trim($line) === $headings[$i])), "page {$n} prints its heading \"{$headings[$i]}\" once");
            }

            $texts[] = $text;
        }

        return $texts;
    }

    /** @return array<string, string> */
    private function unzip(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'keep-package-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true, 'the ZIP is whole');
        $files = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);

        return $files;
    }

    /** @return list<array<string, string>> */
    private function readCsv(string $bytes): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes);
        $lines = array_map('str_getcsv', preg_split('/\r\n/', rtrim(substr($bytes, 3), "\r\n")));
        $header = array_shift($lines);

        return array_map(static fn (array $l): array => array_combine($header, $l), $lines);
    }

    private static function cents(string $plain): int
    {
        return (int) round(((float) $plain) * 100);
    }

    public function test_the_2026_package_is_the_fixtures_row_by_row_and_every_pdf_total_is_the_sum_of_its_csv_rows(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->at('2027-01-20 11:00');
        $expected = $this->taxExpected()['package'];

        $files = $this->makePackage(2026);
        $this->assertSame($expected['manifest_files'], array_keys($files));

        // The manifest: each file's name, size and SHA-256, Keep's version, the date made.
        $manifest = json_decode($files['manifest.json'], true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(2026, $manifest['tax_year']);
        $this->assertSame((string) config('anvil.version'), $manifest['keep_version']);
        $this->assertSame($expected['sign_rule'], $manifest['sign_rule']);
        $this->assertFalse($manifest['with_documents']);
        $this->assertSame(array_slice($expected['manifest_files'], 0, -1), array_column($manifest['files'], 'name'));
        foreach ($manifest['files'] as $entry) {
            $this->assertSame(strlen($files[$entry['name']]), $entry['size']);
            $this->assertSame(hash('sha256', $files[$entry['name']]), $entry['sha256']);
        }

        // The PDF: a PDF, seven US Letter pages.
        $pdf = $files['summary.pdf'];
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(count($expected['pdf_pages']), preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        $this->assertMatchesRegularExpression('#/MediaBox\s*\[\s*0\.?0*\s+0\.?0*\s+612\.?0*\s+792\.?0*\s*\]#', $pdf, 'US Letter');
        $pages = $this->assertReadablePdf($pdf, count($expected['pdf_pages']), $expected['pdf_pages']);
        $this->assertStringContainsString('page 1 of 7', $pages[0]);
        $this->assertStringContainsString('Alameda Clothing Closet: Two bags of clothing, the value you stated', $pages[2]);
        $this->assertStringContainsString('income-by-category.csv Money in by category', $pages[0], 'the file name on one line');

        // Every CSV: the rows expected.json lists, in order, field by field.
        $csv = [];
        foreach ($expected['csv'] as $name => $rows) {
            $csv[$name] = $this->readCsv($files[$name]);
            $this->assertSame($expected['csv_rows'][$name], count($csv[$name]), $name);
            if ($name !== 'income-by-category.csv') {
                $this->assertSame(array_column($rows, 'ref'), array_column($csv[$name], 'reference'), $name.' references');
            }
        }

        $this->assertTagRows($expected['csv']['tags.csv'], $csv['tags.csv']);
        $this->assertTagRows($expected['csv']['medical.csv'], $csv['medical.csv']);
        $this->assertCharitableRows($expected['csv']['charitable.csv'], $csv['charitable.csv']);
        $this->assertPaymentRows($expected['csv']['payments.csv'], $csv['payments.csv']);
        $this->assertGainRows($expected['csv']['gains.csv'], $csv['gains.csv']);
        $this->assertIncomeRows($expected['csv']['income-by-category.csv'], $csv['income-by-category.csv']);

        // Every row names something that exists, with its date and amount.
        foreach (['tags.csv', 'medical.csv', 'charitable.csv', 'payments.csv', 'income-by-category.csv'] as $name) {
            foreach ($csv[$name] as $row) {
                $this->assertRowExists($name, $row);
            }
        }

        // The PDF's totals, from the page it is made of: each the sum of the amount of the rows its references name, and the expected figure.
        $data = app(PackageData::class)->year(2026);
        $html = app(PackageMaker::class)->pdfHtml(2026, self::SECTIONS, $data, CarbonImmutable::parse('2027-01-20 11:00'), null);
        $this->assertSame($expected['pdf_pages'], $this->texts($html, '//section/*[self::h1 or self::h2][1]'));
        $this->assertStringContainsString(PackageMaker::DISCLAIMER, $html);
        $this->assertStringContainsString('<style>'.PackageMaker::PAGE_MARGINS.'</style></head>', $html, 'the margins that keep the running line and footer on the paper');
        $this->assertStringContainsString($expected['sign_rule'], $html);

        $byRef = [];
        foreach ($csv as $name => $rows) {
            foreach ($rows as $row) {
                $byRef[$row['reference']] = $name === 'gains.csv' ? self::cents($row['gain']) : self::cents($row['amount']);
            }
        }

        $totals = $this->nodes($html, '//*[@data-total]');
        $this->assertGreaterThan(20, count($totals));
        foreach ($totals as $node) {
            $sum = 0;
            foreach ($this->expand($node->getAttribute('data-refs')) as $ref) {
                $this->assertArrayHasKey($ref, $byRef, "{$ref} is a row of a CSV");
                $sum += $byRef[$ref];
            }
            $this->assertSame((int) $node->getAttribute('data-total'), $sum, 'the total of '.$node->getAttribute('data-refs'));
        }

        $pdf = $expected['pdf'];
        $tagTotals = [];
        foreach ($data['tags']['summary']['by_tag'] as $row) {
            $tagTotals[$row['tag']] = ['count' => $row['count'], 'total' => $row['total']->minor()];
        }
        foreach ($pdf['tags'] as $key => $figure) {
            $this->assertSame($figure, $tagTotals[$this->taxTags[$key]->name], $key);
        }
        $this->assertSame($pdf['charitable']['money_given'], $data['charitable']['summary']['money_given']->minor());
        $this->assertSame($pdf['charitable']['not_in_money'], $data['charitable']['summary']['not_in_money']->minor());
        $this->assertSame($pdf['medical']['total'], $data['medical']['summary']['total']->minor());
        $this->assertSame($pdf['payments']['estimated'], $data['payments']['summary']['payees'][0]['total']->minor());
        $this->assertSame([$pdf['payments']['withheld_federal'], $pdf['payments']['withheld_state']], array_map(static fn (array $w): int => $w['total']->minor(), $data['payments']['summary']['withholding']));
        $this->assertSame($pdf['gains']['short'], $data['gains']['summary']['short']['gain']);
        $this->assertSame($pdf['gains']['long'], $data['gains']['summary']['long']['gain']);
        $this->assertSame($pdf['income']['total'], $data['income']['summary']['total']->minor());

        // The package was recorded, not kept; its manifest's SHA-256 and who made it.
        $package = TaxPackage::query()->sole();
        $this->assertSame(hash('sha256', $files['manifest.json']), $package->manifest_sha256);
        $this->assertSame(self::SECTIONS, $package->sectionList());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::TAX_PACKAGE_MADE)->count());
    }

    public function test_2025_and_2027_packages_are_the_fixtures_too(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->at('2027-01-20 11:00');
        $byYear = $this->taxExpected()['tags_by_year'];

        $files = $this->makePackage(2025);
        $this->assertReadablePdf($files['summary.pdf'], PackageMaker::pageCount($files['summary.pdf']));
        $tags = $this->readCsv($files['tags.csv']);
        foreach ($byYear['2025'] as $figure) {
            $mine = array_values(array_filter($tags, static fn (array $r): bool => $r['tag'] === $figure['name']));
            $this->assertCount($figure['count'], $mine, $figure['name']);
            $this->assertSame($figure['total'], array_sum(array_map(self::cents(...), array_column($mine, 'amount'))), $figure['name']);
        }
        $this->assertSame(array_sum(array_column($byYear['2025'], 'count')), count($tags));

        // 2027: nothing recorded, so nothing to make: the button is off and says why.
        $this->get(route('taxes.package', ['year' => 2027]))->assertOk()
            ->assertSeeText('Nothing recorded for 2027: no tagged item, payment, document or sale.');
        $this->assertSame(['Make the package'], $this->texts($this->get(route('taxes.package', ['year' => 2027]))->getContent(), '//button[@disabled]'));
        $this->post(route('taxes.package.make'), ['year' => 2027, 'sections' => self::SECTIONS])
            ->assertRedirect(route('taxes.package', ['year' => 2027]))->assertSessionHasErrors(['form']);
        $this->assertSame(0, array_sum(array_column($byYear['2027'], 'count')));
    }

    public function test_the_documents_go_in_decrypted_only_when_ticked_and_one_that_cant_be_opened_stops_it(): void
    {
        $this->buildTheTaxYear();
        $this->at('2027-01-20 11:00');
        $expected = $this->taxExpected()['package'];

        // Not ticked: no document, and nothing of one, in the ZIP.
        $files = $this->makePackage(2026, ['tags']);
        $this->assertSame(['summary.pdf', 'tags.csv', 'manifest.json'], array_keys($files));

        // Ticked: each document decrypted, its bytes the original's.
        $files = $this->makePackage(2026, self::SECTIONS, true);
        $names = array_keys($files);
        $this->assertCount(count($expected['manifest_files_with_documents']), $names);
        $documents = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'documents/')));
        $this->assertCount(5, $documents);
        foreach (['d1', 'd2', 'd3', 'd4', 'd5'] as $i => $id) {
            $this->assertStringStartsWith('documents/DOC-'.($i + 1).'-', $documents[$i]);
            $this->assertSame($this->taxDocumentBytes[$id], $files[$documents[$i]], $id);
        }
        $manifest = json_decode($files['manifest.json'], true, 8, JSON_THROW_ON_ERROR);
        $this->assertTrue($manifest['with_documents']);
        $this->assertSame(hash('sha256', $this->taxDocumentBytes['d2']), $manifest['files'][7 + 1]['sha256']);

        // A stored file damaged: nothing is sent, the reason is shown, with the way to the document.
        $d2 = $this->taxDocuments['d2'];
        file_put_contents(Vault::store()->path($d2->storedFile->encrypted_sha256), 'damaged');
        $made = TaxPackage::query()->count();
        $this->post(route('taxes.package.make'), ['year' => 2026, 'sections' => self::SECTIONS, 'documents' => '1'])
            ->assertRedirect(route('taxes.package', ['year' => 2026]));
        $page = $this->get(route('taxes.package', ['year' => 2026]))->assertOk();
        $page->assertSeeText("The package for 2026 wasn't made, and nothing was downloaded. The document “Larkspur Securities year-end statement” can't be opened with this install's key, so Keep couldn't put it in the package.", false);
        $page->assertSee(route('taxes.documents.show', $d2), false)->assertSeeText('See the document');
        $this->assertSame($made, TaxPackage::query()->count(), 'a package not made is not recorded');
        $this->get(route('taxes.documents.show', $d2))->assertSeeText(VaultException::CANT_OPEN, false);

        // Without the documents it is made.
        $this->assertArrayHasKey('summary.pdf', $this->makePackage(2026));
    }

    public function test_the_package_page_shows_each_section_with_its_rows_and_what_changed_since_the_last_package(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->at('2027-01-20 11:00');

        $page = $this->get(route('taxes.package', ['year' => 2026]))->assertOk();
        foreach (['tags.csv, 116 rows', 'charitable.csv, 5 rows', 'medical.csv, 45 rows', 'payments.csv, 56 rows', 'gains.csv, 11 rows', 'income-by-category.csv, 69 rows', 'Include the 5 documents for the year, decrypted', 'Off unless you tick it. The ZIP is not encrypted: anyone who gets it can read what is in it.', PackageMaker::DISCLAIMER] as $text) {
            $page->assertSeeText($text, false);
        }
        $page->assertDontSeeText('Changed since');

        $this->makePackage(2026);
        $this->get(route('taxes.package', ['year' => 2026]))->assertSeeText('Nothing it lists has changed since.')->assertDontSeeText('Changed since the package');

        // A medical purchase's amount changed afterwards: the year says so, and lists it.
        $this->at('2027-02-02 09:00');
        $walgreens = Transaction::query()->where('payee', 'Walgreens')->where('date', '2026-01-08')->sole();
        app(TransactionService::class)->edit($walgreens, ['amount' => Money::of('-11.43')]);
        $page = $this->get(route('taxes.package', ['year' => 2026]))->assertOk();
        $page->assertSeeText('Changed since the package of January 20, 2027.');
        $changes = $this->get(route('taxes.package.changes', ['year' => 2026]))->assertOk();
        $changes->assertSeeText('Changed: Tags by purpose: Walgreens, Jan 8, 2026, $10.43, now Tags by purpose: Walgreens, Jan 8, 2026, $11.43');
        $changes->assertSeeText('Changed: Medical: Walgreens, Jan 8, 2026, $10.43, now Medical: Walgreens, Jan 8, 2026, $11.43');
        $this->get(route('taxes', ['year' => 2026]))->assertSeeText('Changed since the package of January 20, 2027');
    }

    /** @param list<array<string, mixed>> $expected @param list<array<string, string>> $actual */
    private function assertTagRows(array $expected, array $actual): void
    {
        foreach ($expected as $i => $e) {
            $a = $actual[$i];
            $this->assertSame(
                [$e['ref'], $e['date'], $e['tax_year'], $e['moved_from'] ?? '', $e['reason'] ?? '', $e['account_name'], $e['payee'], $e['bank'] ?? '', $e['category'], $e['line_memo'] ?? '', $e['set_by'], $e['amount'], $e['recorded_amount']],
                [$a['reference'], $a['date'], $a['tax_year'], $a['moved_from'], $a['moved_reason'], $a['account'], $a['payee'], $a['bank_text'], $a['category'], $a['line_memo'], $a['set_by'], self::cents($a['amount']), self::cents($a['recorded_amount'])],
                $e['ref'],
            );
            $this->assertStringContainsString($e['tag_name'], $a['tag'], $e['ref']);
            $this->assertSame(str_contains($e['item'], ' line '), $a['split_line_id'] !== '', $e['ref'].' names its split line');
            if ($e['rule'] !== null) {
                $this->assertNotSame('', $a['rule_id']);
            }
        }
    }

    /** @param list<array<string, mixed>> $expected @param list<array<string, string>> $actual */
    private function assertCharitableRows(array $expected, array $actual): void
    {
        $titles = array_map(fn (TaxDocument $d): string => $d->title, $this->taxDocuments);

        foreach ($expected as $i => $e) {
            $a = $actual[$i];
            $this->assertSame($e['ref'], $a['reference']);
            $this->assertSame($e['date'], $a['date']);
            $this->assertSame($e['payee'], $a['payee']);
            $this->assertSame($e['amount'], self::cents($a['amount']));
            $this->assertSame($e['recorded_amount'], $a['recorded_amount'] === '' ? null : self::cents($a['recorded_amount']));
            $this->assertSame(implode('; ', array_map(static fn (string $d): string => $titles[$d], $e['documents'])), $a['documents'], $e['ref']);
            $this->assertSame($e['mark'] ?? '', $a['mark'], $e['ref']);
            if (str_starts_with($e['ref'], 'CHV-')) {
                $this->assertSame((string) $this->taxItems[$e['item']]->id, $a['gift_id']);
                $this->assertSame($e['description'], $a['description']);
            } else {
                $this->assertSame($e['moved_from'] ?? '', $a['moved_from']);
            }
        }
    }

    /** @param list<array<string, mixed>> $expected @param list<array<string, string>> $actual */
    private function assertPaymentRows(array $expected, array $actual): void
    {
        foreach ($expected as $i => $e) {
            $a = $actual[$i];
            $this->assertSame($e['ref'], $a['reference']);
            $this->assertSame($e['amount'], self::cents($a['amount']), $e['ref']);
            $this->assertSame($e['recorded_amount'], self::cents($a['recorded_amount']), $e['ref']);
            $this->assertSame($e['date'], $a['date'], $e['ref']);
            if (str_starts_with($e['ref'], 'PAY-')) {
                $this->assertSame('payment', $a['kind_of_row']);
                $this->assertSame((string) $this->taxPayments[$e['id']]->id, $a['payment_id']);
                $this->assertSame([$e['paid_to'], $e['kind'], $e['period'], $e['due_on'] ?? '', $e['paid_on'], $e['tax_year'], $e['paid_from']], [$a['paid_to'], $a['kind'], $a['period'], $a['due_on'], $a['paid_on'], $a['tax_year'], $a['account']]);
            } else {
                $this->assertSame('withholding', $a['kind_of_row']);
                $this->assertSame([$e['payee'], $e['line_memo'], $e['tag_name']], [$a['payee'], $a['line_memo'], $a['tag']]);
            }
        }
    }

    /** @param list<array<string, mixed>> $expected @param list<array<string, string>> $actual */
    private function assertGainRows(array $expected, array $actual): void
    {
        foreach ($expected as $i => $e) {
            $a = $actual[$i];
            $this->assertSame(
                [$e['ref'], $e['what'], $e['account_name'], $e['symbol'], $e['quantity'], $e['acquired'], $e['sold'], $e['term'], $e['proceeds'], $e['basis'], $e['gain'], $e['basis_missing'] ? 'yes' : 'no', $e['tax_advantaged'] ? 'yes' : 'no', $e['left_out_because'] ?? ''],
                [$a['reference'], $a['what'], $a['account'], $a['symbol'], $a['quantity'], $a['acquired'], $a['sold'], $a['term'], self::cents($a['proceeds']), $a['basis'] === '' ? null : self::cents($a['basis']), $a['gain'] === '' ? null : self::cents($a['gain']), $a['basis_missing'], $a['tax_advantaged'], $a['left_out_because']],
                $e['ref'],
            );
            $sale = DB::table('investment_activities')->where('id', (int) $a['sale_activity_id'])->first();
            $this->assertNotNull($sale, $e['ref'].' names a sale that exists');
            $this->assertSame($e['sold'], substr((string) $sale->date, 0, 10));
            $this->assertNotNull(DB::table('investment_activities')->where('id', (int) $a['origin_activity_id'])->first(), $e['ref'].' names the lot it came from');
        }
    }

    /** @param list<array<string, mixed>> $expected @param list<array<string, string>> $actual */
    private function assertIncomeRows(array $expected, array $actual): void
    {
        // Rows of one category on one day follow Keep's order (the account made first, then the
        // transaction); expected.json orders them by its own account keys ("brk" before "chk").
        // So each category's references are compared as a run, and its rows as a set, to the cent.
        $project = static fn (array $rows, callable $f): array => array_map($f, $rows);
        $byCategory = static function (array $rows, string $refKey): array {
            $out = [];
            foreach ($rows as $r) {
                $out[$r['category']][] = $r[$refKey];
            }

            return $out;
        };
        $this->assertSame($byCategory($expected, 'ref'), $byCategory($actual, 'reference'));

        // An investment row's payee is the activity's description, which Keep writes with a capital ("Dividend HLI").
        $e = $project($expected, static fn (array $e): string => implode('|', [$e['category'], $e['date'], $e['account_name'], mb_strtolower($e['payee']), $e['amount'], $e['recorded_amount']]));
        $a = $project($actual, static fn (array $a): string => implode('|', [$a['category'], $a['date'], $a['account'], mb_strtolower($a['payee']), self::cents($a['amount']), self::cents($a['recorded_amount'])]));
        sort($e);
        sort($a);
        $this->assertSame($e, $a);
    }

    /** @param array<string, string> $row */
    private function assertRowExists(string $csv, array $row): void
    {
        $ref = $csv.' '.$row['reference'];

        if (($row['gift_id'] ?? '') !== '') {
            $this->assertTrue(DB::table('tax_manual_items')->where('id', (int) $row['gift_id'])->where('amount_minor', self::cents($row['amount']))->exists(), $ref);

            return;
        }

        $transaction = Transaction::query()->find((int) $row['transaction_id']);
        $this->assertNotNull($transaction, $ref.' names a transaction that exists');
        $this->assertSame($row['date'] === '' ? $transaction->date->format('Y-m-d') : $row['date'], $transaction->date->format('Y-m-d'), $ref);

        if ($row['split_line_id'] !== '') {
            $line = TransactionSplit::query()->find((int) $row['split_line_id']);
            $this->assertNotNull($line, $ref.' names a split line that exists');
            $this->assertSame($transaction->id, $line->transaction_id, $ref);
            $this->assertSame(self::cents($row['recorded_amount']), $line->amount_minor, $ref);
        } else {
            $this->assertSame(self::cents($row['recorded_amount']), $transaction->amount_minor, $ref);
        }

        if (($row['payment_id'] ?? '') !== '') {
            $this->assertTrue(DB::table('tax_payments')->where('id', (int) $row['payment_id'])->where('transaction_id', $transaction->id)->exists(), $ref);
        }
    }

    /** @return list<string> "MED-1, MED-4 to MED-6" as MED-1, MED-4, MED-5, MED-6 */
    private function expand(string $refs): array
    {
        $out = [];

        foreach (array_filter(array_map('trim', explode(',', $refs))) as $part) {
            if (preg_match('/^([A-Z]+)-(\d+) to [A-Z]+-(\d+)$/', $part, $m) === 1) {
                foreach (range((int) $m[2], (int) $m[3]) as $n) {
                    $out[] = $m[1].'-'.$n;
                }
            } else {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** @return list<\DOMElement> */
    private function nodes(string $html, string $xpath): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $found = [];
        foreach ((new \DOMXPath($dom))->query($xpath) as $node) {
            $found[] = $node;
        }

        return $found;
    }

    /** @return list<string> */
    private function texts(string $html, string $xpath): array
    {
        return array_map(static fn (\DOMNode $n): string => trim((string) preg_replace('/\s+/u', ' ', $n->textContent)), $this->nodes($html, $xpath));
    }
}
