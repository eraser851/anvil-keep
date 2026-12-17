<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Keep 0.6's fixture extension, the household's tax year 2026: its expected
 * figures (HouseholdTax/expected.json) are what HouseholdTax/expectations.php
 * works out from tax.json and the household's earlier fixtures, so a change to
 * the data cannot leave them stale. The figures worked out by hand
 * (HouseholdTax/WORKED.md) guard the script itself: each is written out here
 * as a number, not read from the script. Every Taxes figure is a positive
 * amount of what it names (spent, given, withheld, paid), a refund lowering it;
 * items keep Keep's sign, money out minus (the proposed decision Z21). No Keep
 * code is used; the tax code does not exist yet. The figures follow the 0.6
 * plan's recommendations for Z1 to Z21, which are not yet approved.
 */
class HouseholdTaxExpectationsTest extends TestCase
{
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdTax/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/HouseholdTax/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/HouseholdTax/expected.json')), $json);
    }

    public function test_the_scripts_own_cross_checks_pass(): void
    {
        // Each paycheck's lines add up to its deposit (Social Security and Medicare at 6.2% and 1.45%), each payment equals its transaction's money out,
        // every PDF figure is the sum of its CSV rows, gains agree with 0.5's summary, the moved items count
        // where they were moved, the documents are synthetic PDFs, nothing new is dated before October 25.
        $checks = self::expected()['checks'];

        $this->assertSame(143, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_each_tag_by_hand(): void
    {
        $tags = self::expected()['tags_by_year'];
        $count = static fn (string $y): array => array_map(static fn (array $t): array => [$t['count'], $t['total']], $tags[$y]);

        // [items, total in cents], each total a positive amount spent, given, withheld or paid.
        $this->assertSame([
            'med' => [45, 149492],
            'char' => [4, 26500],
            'child' => [11, 380500],
            'wfed' => [26, 1402000],
            'wstate' => [26, 714492],
            'estfed' => [4, 160000],
        ], $count('2026'));

        // The gala gift charged January 2, 2027 and the January 14, 2027 payment both count in 2026, not 2027;
        // the library gift of December 8, 2025 counts in 2025 by its date.
        $this->assertSame([0, 0], $count('2027')['char']);
        $this->assertSame([0, 0], $count('2027')['estfed']);
        $this->assertSame([1, 5000], $count('2025')['char']);
        $this->assertSame([8, 18274], $count('2025')['med']);
    }

    public function test_medical_by_hand(): void
    {
        $m = self::expected()['medical'];

        // 45 items: 44 purchases and one CVS refund of $12.50, which lowers the total.
        $this->assertSame(45, $m['rows']);
        $this->assertSame(149492, $m['total']);
        $this->assertSame([1250], array_column($m['refunds'], 'amount'));
        // By the account that paid: the HSA apart from checking and the card.
        $this->assertSame(92530, $m['by_account']['Everyday Checking']['total']);
        $this->assertSame(24752, $m['by_account']['Everyday Cash Mastercard']['total']);
        $this->assertSame(32210, $m['by_account']['Health savings (HSA)']['total']);
        // Only the prescription line of the split Walgreens purchase of November 18 is tagged.
        $split = array_values(array_filter(self::expected()['items_2026'], static fn (array $i): bool => $i['date'] === '2026-11-18'));
        $this->assertSame([[-2915, 'Health › Pharmacy', 'you']], array_map(static fn (array $i): array => [$i['amount'], $i['category'], $i['set_by']], $split));
        // Some by the category's suggested tag, some by a rule, one by hand (and one split line by hand).
        $this->assertSame(['rule' => 34, 'category' => 9, 'you' => 2], self::expected()['set_by_2026']['med']);
    }

    public function test_charitable_by_hand(): void
    {
        $c = self::expected()['charitable'];

        // $40.00 + $50.00 + $100.00 (December 30, on the card) + $75.00 (the gala gift, charged January 2, 2027, moved to 2026) = $265.00.
        $this->assertSame(26500, $c['money_given']);
        // Two bags of clothing at the $85.00 the household stated.
        $this->assertSame(8500, $c['not_in_money']);
        $this->assertSame(['Alameda Clothing Closet' => 8500, 'Alameda County Food Bank' => 9000, 'Eastbay Hospice' => 7500, 'Riverside Animal Rescue' => 10000], $c['by_recipient']);
        $this->assertSame(['No document in the vault', 'No document in the vault', 'No document in the vault', null], array_column($c['money_rows'], 'mark'));
        $this->assertSame([['2027-01-02', '2027', 'Given at the hospice\'s gala on December 12, 2026; the card was charged January 2']], array_map(static fn (array $r): array => [$r['date'], $r['moved_from'], $r['reason']], array_values(array_filter($c['money_rows'], static fn (array $r): bool => $r['moved_from'] !== null))));
    }

    public function test_payments_and_withholding_by_hand(): void
    {
        $e = self::expected();

        // $500.00 + $300.00 + $300.00 in 2026, and $500.00 on January 14, 2027 for 2026.
        $this->assertSame([160000, 110000, 50000], [$e['payments']['total'], $e['payments']['paid_in_2026'], $e['payments']['paid_later']]);
        $this->assertSame(['2026-10-30', '2026-11-30', '2026-12-15', '2027-01-14'], array_column($e['payments']['rows'], 'paid_on'));
        $this->assertSame(['October', 'November', 'December', '4th quarter'], array_column($e['payments']['rows'], 'period'));
        // The target the household typed, and the difference by exact subtraction: $1,600.00 - $1,750.00.
        $this->assertSame([175000, -15000], [$e['payments']['target']['amount'], $e['payments']['difference']]);
        // 6 paychecks of $3,091.48 (gross $4,400.00) and 20 of $3,184.22 (gross $4,540.00):
        // federal 6 x $520.00 + 20 x $545.00, state 6 x $265.92 + 20 x $277.47, gross 6 x $4,400.00 + 20 x $4,540.00.
        $this->assertSame([26, 1402000, 714492, 11720000], [$e['withholding']['paychecks'], $e['withholding']['federal'], $e['withholding']['state'], $e['withholding']['gross_pay']]);
    }

    public function test_untagged_paycheck_lines_count_in_no_tag(): void
    {
        $e = self::expected();
        $tax = json_decode((string) file_get_contents(base_path('tests/Support/HouseholdTax/tax.json')), true, 512, JSON_THROW_ON_ERROR);

        // Each paycheck: gross, two tagged income-tax lines, and three lines with no tag (Social Security,
        // Medicare, the before-tax premium), adding up to the deposit, which is unchanged.
        foreach (['309148' => [440000, 27280, 6380], '318422' => [454000, 28148, 6583]] as $deposit => [$gross, $ss, $medicare]) {
            $lines = $tax['paycheck_splits']['by_amount'][$deposit];
            $this->assertSame((int) $deposit, array_sum(array_column($lines, 1)));
            $this->assertSame([$gross, -$ss, -$medicare, -18600], [$lines[0][1], $lines[3][1], $lines[4][1], $lines[5][1]]);
            $this->assertSame([null, 'wfed', 'wstate', null, null, null], array_column($lines, 3));
        }

        // No item of any year is a Social Security, Medicare or premium line...
        $this->assertSame([], array_values(array_filter($e['items_2026'], static fn (array $i): bool => in_array($i['category'], ['Taxes › Payroll taxes', 'Bills › Insurance'], true))));
        // ...so every tag total is what it would be without them: withholding is the income-tax lines only,
        // and the six totals add up to the 116 tagged items and nothing else.
        $this->assertSame(1402000 + 714492, array_sum($e['withholding']['by_month']));
        $this->assertSame(149492 + 26500 + 380500 + 1402000 + 714492 + 160000, array_sum(array_column($e['tags_by_year']['2026'], 'total')));
        $this->assertSame(-(149492 + 26500 + 380500 + 1402000 + 714492 + 160000), array_sum(array_column($e['items_2026'], 'amount')));
        // Spending's months rise by everything taken from gross pay: $1,308.52 a paycheck to March, $1,355.78 after.
        $this->assertSame(['2026-01' => 261704, '2026-04' => 406734, '2026-05' => 271156], array_intersect_key($e['spending_changes']['deductions_by_month'], ['2026-01' => 0, '2026-04' => 0, '2026-05' => 0]));
    }

    public function test_gains_by_hand(): void
    {
        $g = self::expected()['gains'];

        // As 0.5's summary for 2026: [proceeds, basis, gain, pieces].
        $this->assertSame([298416, 296360, 2056, 6], array_values($g['totals']['short']));
        $this->assertSame([669468, 585083, 84385, 3], array_values($g['totals']['long']));
        // Basis missing (OBCO) and the tax-advantaged IRA's TGTM listed apart, not added.
        $this->assertSame([['OBCO', 'Basis missing'], ['TGTM', 'Tax-advantaged account']], array_map(static fn (array $r): array => [$r['symbol'], $r['left_out_because']], $g['rows']['left_out']));
        // Crypto in the same list: the BTC trade and the network fee.
        $this->assertSame(2, count(array_filter($g['rows']['short'], static fn (array $r): bool => $r['crypto'])));
    }

    public function test_money_in_by_category_by_hand(): void
    {
        $i = self::expected()['income_by_category'];

        $this->assertSame([
            'Income › Dividends' => 4218,
            'Income › Interest' => 27763,
            'Income › Other income' => 127500,
            'Income › Paycheck' => 11720000,
            'No category' => 4500,
        ], array_map(static fn (array $c): int => $c['total'], $i['by_category']));
        $this->assertSame(11883981, $i['total']);
    }

    public function test_the_package_by_hand(): void
    {
        $p = self::expected()['package'];

        $this->assertSame(['tags.csv' => 116, 'charitable.csv' => 5, 'medical.csv' => 45, 'payments.csv' => 56, 'gains.csv' => 11, 'income-by-category.csv' => 69], $p['csv_rows']);
        $this->assertSame(['summary.pdf', 'tags.csv', 'charitable.csv', 'medical.csv', 'payments.csv', 'gains.csv', 'income-by-category.csv', 'manifest.json'], $p['manifest_files']);
        $this->assertSame('MED-3', $p['csv']['medical.csv'][2]['ref']);
        // A CSV row's amount follows the summaries (positive spent); recorded_amount is Keep's sign.
        $this->assertSame([3000, -3000], [$p['csv']['medical.csv'][2]['amount'], $p['csv']['medical.csv'][2]['recorded_amount']]);
        $this->assertSame([-1250, 1250], array_values(array_map(static fn (array $r): array => [$r['amount'], $r['recorded_amount']], array_filter($p['csv']['medical.csv'], static fn (array $r): bool => $r['recorded_amount'] > 0)))[0]);
        $this->assertSame([149492, 26500, 8500, 160000, 1402000, 714492], [$p['pdf']['medical']['total'], $p['pdf']['charitable']['money_given'], $p['pdf']['charitable']['not_in_money'], $p['pdf']['payments']['estimated'], $p['pdf']['payments']['withheld_federal'], $p['pdf']['payments']['withheld_state']]);
    }

    public function test_the_vault_documents_are_synthetic_and_stable(): void
    {
        $tax = json_decode((string) file_get_contents(base_path('tests/Support/HouseholdTax/tax.json')), true, 512, JSON_THROW_ON_ERROR);
        $make = require base_path('tests/Support/HouseholdTax/documents.php');
        $bytes = $make($tax['documents']);

        $this->assertCount(5, $bytes);
        foreach (self::expected()['vault'] as $doc) {
            $pdf = $bytes[$doc['id']];
            $this->assertStringStartsWith('%PDF-1.4', $pdf);
            $this->assertStringContainsString('SYNTHETIC TEST DOCUMENT - NOT A REAL RECORD', $pdf);
            $this->assertSame($doc['sha256'], hash('sha256', $pdf));
            $this->assertSame($doc['size'], strlen($pdf));
            // The cross-reference table points at each object.
            preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m);
            $this->assertStringStartsWith('xref', substr($pdf, (int) $m[1]));
        }
    }
}
