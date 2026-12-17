<?php

namespace Tests\Feature\Taxes;

use App\Invest\Gains;
use App\Models\Account;
use App\Money\Money;
use App\Taxes\IncomeByCategory;
use App\Taxes\PaymentsYear;
use App\Taxes\PurposeItems;
use Illuminate\Support\Str;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheTaxYear;
use Tests\TestCase;

/**
 * Keep 0.6, step 8, against the fixture's tax year (KEEP_0.6_PLAN.md,
 * sections C, D, J and "Done when"): with the payments, the target and the
 * gift not in money recorded through Keep's own services (BuildsTheTaxYear),
 * medical (by paying account and payee, the CVS refund lowering it),
 * charitable giving (money and not in money, by recipient), payments (the
 * January 2027 payment counted in 2026), the target and "paid less your
 * target", withholding (by tag, by month, the paychecks' gross pay) and money
 * in by category are exactly what HouseholdTax/expected.json works out
 * without Keep's code, to the cent. And every total the Year tab shows for
 * 2025, 2026 and 2027 links to a list whose rows add up to it, to the cent.
 */
class HouseholdTaxYearTest extends TestCase
{
    use BuildsTheTaxYear;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_medical_charitable_payments_withholding_and_money_in_are_the_fixtures_to_the_cent(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $expected = $this->taxExpected();

        // Medical: the total, by paying account, by payee, every item, the refund lowering it.
        $medical = app(PurposeItems::class)->medical(2026);
        $this->assertSame((int) $expected['medical']['total'], $medical['total']->minor());
        $this->assertSame((int) $expected['medical']['rows'], $medical['items']->count());
        $this->assertSame(
            $expected['medical']['by_account'],
            collect($medical['by_account'])->mapWithKeys(fn (array $r): array => [$r['name'] => ['count' => $r['count'], 'total' => $r['total']->minor()]])->all(),
        );
        $this->assertSame(
            $expected['medical']['by_payee'],
            collect($medical['by_payee'])->mapWithKeys(fn (array $r): array => [$r['payee'] => ['count' => $r['count'], 'total' => $r['total']->minor()]])->sortKeys()->all(),
        );
        $this->assertSame(['2026-11-09'], $medical['refunds']->pluck('date')->all());

        // Charitable: money given, not in money at the value stated, by recipient.
        $charitable = app(PurposeItems::class)->charitable(2026);
        $this->assertSame((int) $expected['charitable']['money_given'], $charitable['given']->minor());
        $this->assertSame((int) $expected['charitable']['not_in_money'], $charitable['not_in_money']->minor());
        $this->assertSame((int) $expected['headline']['charitable_total'], $charitable['together']->minor());
        $this->assertSame(count($expected['charitable']['money_rows']), $charitable['money']->count());
        $this->assertSame(
            $expected['charitable']['by_recipient'],
            collect($charitable['by_recipient'])->mapWithKeys(fn (array $r): array => [$r['recipient'] => $r['total']->minor()])->sortKeys()->all(),
        );

        // Payments: by their own tax year; the target; paid less the target, a subtraction.
        $payments = app(PaymentsYear::class)->byPayee(2026);
        $this->assertCount(1, $payments);
        $federal = $payments[0];
        $this->assertSame('Federal', $federal['paid_to']);
        $this->assertSame((int) $expected['payments']['total'], $federal['total']->minor());
        $this->assertSame((int) $expected['payments']['paid_in_2026'], $federal['in_year']->minor());
        $this->assertSame([['when' => 'January 2027', 'total' => (int) $expected['payments']['paid_later']]], array_map(fn (array $e): array => ['when' => $e['when'], 'total' => $e['total']->minor()], $federal['elsewhere']));
        $this->assertSame((int) $expected['payments']['target']['amount'], $federal['target']->amount_minor);
        $this->assertSame((int) $expected['payments']['difference'], $federal['difference']->minor());
        $this->assertTrue($federal['all_estimated']);
        $this->assertSame(
            array_map(fn (array $p): array => [$p['period'], $p['paid_on'], $p['due_on'], $p['amount'], $p['paid_from']], $expected['payments']['rows']),
            $federal['rows']->map(fn ($p): array => [$p->period, $p->paid_on->format('Y-m-d'), $p->due_on?->format('Y-m-d'), $p->amount_minor, $p->transaction->account->name])->all(),
        );
        $this->assertSame([], app(PaymentsYear::class)->byPayee(2027));
        $this->assertCount(0, app(PaymentsYear::class)->notRecorded(2026));

        // Withholding: by tag, by month, the 26 paychecks and their gross pay.
        $withholding = app(PaymentsYear::class)->withholding(2026);
        $byTag = collect($withholding['by_tag'])->mapWithKeys(fn (array $w): array => [$w['tag']->id => $w['total']->minor()]);
        $this->assertSame((int) $expected['withholding']['federal'], $byTag[$this->taxTags['wfed']->id]);
        $this->assertSame((int) $expected['withholding']['state'], $byTag[$this->taxTags['wstate']->id]);
        $this->assertSame((int) $expected['withholding']['paychecks'], count($withholding['paychecks']));
        $this->assertSame((int) $expected['withholding']['gross_pay'], $withholding['gross']->minor());
        $this->assertSame($expected['withholding']['by_month'], collect($withholding['by_month'])->mapWithKeys(fn (array $m): array => [$m['month'] => $m['total']->minor()])->all());
        $this->assertSame(array_sum($expected['withholding']['by_month']), $withholding['total']->minor());

        // Money in by category, for reference.
        $income = app(IncomeByCategory::class)->year(2026);
        $this->assertSame((int) $expected['income_by_category']['total'], $income['total']->minor());
        $this->assertSame((int) $expected['income_by_category']['rows'], $income['count']);
        $this->assertSame(
            $expected['income_by_category']['by_category'],
            collect($income['groups'])->mapWithKeys(fn (array $g): array => [$g['label'] => ['count' => $g['rows']->count(), 'total' => $g['total']->minor()]])->all(),
        );

        // Gains: 0.5's summary for 2026, read as it is, by term; two pieces left out.
        $gains = app(Gains::class)->summary('2026');
        foreach (['short', 'long'] as $term) {
            $t = $gains[$term];
            $this->assertSame($expected['gains']['totals'][$term], ['proceeds' => $t['proceeds']->minor(), 'basis' => $t['basis']->minor(), 'gain' => $t['gain']->minor(), 'pieces' => $t['pieces']]);
        }
        $this->assertSame((int) $expected['headline']['gains_left_out'], count($gains['basis_missing']) + count($gains['tax_advantaged']));
        $this->get(route('taxes.gains', ['year' => 2026]))->assertOk()
            ->assertSee('Keep does not adjust for wash sales')->assertSee('Held one year or less.')->assertSee('Sold later than one year after the day acquired.')
            ->assertSee('+$20.56')->assertSee('+$843.85')->assertSee('Left out of these totals')
            ->assertSee('OBCO')->assertSee('enter its basis in Plan › Investments')->assertSee('TGTM')->assertSee('a tax-advantaged account.');
        $this->get(route('taxes.gains', ['year' => 2027]))->assertOk()->assertSee('No sales in 2027')->assertSee('Show 2026');

        // The pages say it as the mockups do.
        $this->get(route('taxes.payments', ['year' => 2026]))->assertOk()
            ->assertSee('Paid for 2026')->assertSee('$1,600.00')->assertSee('Your target')->assertSee('$1,750.00')
            ->assertSee('Paid less your target')->assertSee('−$150.00')->assertSee('From my preparer, after the August sale')
            ->assertSee('Paid in 2027, for 2026')->assertSee('$1,100.00 paid in 2026, $500.00 in January 2027')
            ->assertSee('Not given')->assertSee('Typed by you')->assertSee('Federal · Estimated')
            ->assertSee('Withholding by month')->assertSee('April and October each had 3 paychecks.')
            ->assertSee('One paycheck, $3,184.22 deposited')->assertSee('Gross pay on the same paychecks');
        $this->get(route('taxes.medical', ['year' => 2026]))->assertOk()
            ->assertSee('The CVS/Pharmacy total includes a refund of $12.50 on Nov 9, 2026, which lowers it.');
        $this->get(route('taxes.charitable', ['year' => 2026]))->assertOk()
            ->assertSee('Two bags of clothing')->assertSee('Moved from 2027: “Given at the hospice&#039;s gala on December 12, 2026; the card was charged January 2”', false);
    }

    /**
     * Every total on the Year tab for 2025, 2026 and 2027 links to a list,
     * and the list's rows add up to it, to the cent: medical (and each paying
     * account's), money given, not in money, together, each payee's payments,
     * each Withholding tag, the statement figures, gains by term, each
     * category of money in and its total, and the paychecks' gross pay.
     */
    public function test_every_total_on_the_year_tab_links_to_a_list_that_adds_up_to_it(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $seen = [];

        foreach (['2025', '2026', '2027'] as $year) {
            $page = $this->xpath($this->htmlDocument($this->get(route('taxes', ['year' => $year]))->assertOk()->getContent()));
            $links = $page->query('//a[@data-total]');

            foreach ($links as $link) {
                $kind = $link->getAttribute('data-total');
                $shown = trim(preg_replace('/:.*$/su', '', trim($link->textContent)) ?? '');
                $sum = $this->listSum($kind, $link->getAttribute('href'));
                $want = in_array($kind, ['short', 'long'], true) ? Money::ofMinor($sum)->formatSigned() : Money::ofMinor($sum)->format();
                $this->assertSame($want, $shown, "{$year}: the {$kind} total and the list it links to");
                $seen[$year][$kind] = true;
            }

            // The Payments tab's paychecks: their gross pay adds up to the figure that links to them.
            $payments = $this->xpath($this->htmlDocument($this->get(route('taxes.payments', ['year' => $year]))->assertOk()->getContent()));
            foreach ($payments->query('//a[@data-total="gross"]') as $link) {
                $this->assertSame(Money::ofMinor($this->listSum('gross', $link->getAttribute('href')))->format(), trim(preg_replace('/:.*$/su', '', trim($link->textContent)) ?? ''));
                $seen[$year]['gross'] = true;
            }
        }

        // 2026 has every kind but the statement figures (the household typed none).
        $this->assertEqualsCanonicalizing(['medical', 'medical-account', 'given', 'goods', 'together', 'paid', 'withheld', 'short', 'long', 'income-category', 'income', 'gross'], array_keys($seen['2026']));
        // Its money in: each category's total, adding up to the whole.
        $income = app(IncomeByCategory::class)->year(2026);
        $this->assertSame($income['total']->minor(), array_sum(array_map(fn (array $g): int => $g['total']->minor(), $income['groups'])));
    }

    /** The sum of the rows of the list a Year tab total links to, by the kind of total. */
    private function listSum(string $kind, string $href): int
    {
        $fragment = Str::after($href, '#');
        $url = Str::before($href, '#');
        $x = $this->xpath($this->htmlDocument($this->get($url)->assertOk()->getContent()));
        $query = match ($kind) {
            'medical', 'medical-account' => '//table[@data-tax-list="medical"]/tbody/tr/@data-amount-minor',
            'given' => '//table[@data-tax-list="given"]/tbody/tr/@data-amount-minor',
            'goods' => '//table[@data-tax-list="goods"]/tbody/tr/@data-amount-minor',
            'together' => '//table[@data-tax-list="together"]/tbody/tr/@data-amount-minor',
            'paid' => '//section[@aria-labelledby="'.$fragment.'"]//table[@data-tax-list="payments"]/tbody/tr/@data-amount-minor',
            'withheld' => '//table[@data-tag-items]/tbody/tr/@data-amount-minor',
            'statement' => '//table[@data-tax-list="statements"]/tbody/tr/@data-amount-minor',
            'short', 'long' => '//section[@aria-labelledby="'.$fragment.'"]//table[contains(@class, "piece-table")]/tbody/tr/@data-gain-minor',
            'income-category' => '//section[@aria-labelledby="'.$fragment.'"]//table[@data-tax-list="income"]/tbody/tr/@data-amount-minor',
            'income' => '//table[@data-tax-list="income"]/tbody/tr/@data-amount-minor',
            'gross' => '//table[@data-tax-list="paychecks"]/tbody/tr/@data-amount-minor',
        };
        $sum = 0;
        $rows = $x->query($query);

        foreach ($rows as $attribute) {
            $sum += (int) $attribute->nodeValue;
        }

        return $sum;
    }

    public function test_each_paying_accounts_medical_list_adds_up_to_its_figure(): void
    {
        $this->buildTheTaxYear();
        $medical = app(PurposeItems::class)->medical(2026);

        foreach ($medical['by_account'] as $row) {
            $x = $this->xpath($this->htmlDocument($this->get(route('taxes.medical', ['year' => 2026, 'account' => $row['account_id']]))->assertOk()->getContent()));
            $sum = 0;
            foreach ($x->query('//table[@data-tax-list="medical"]/tbody/tr/@data-amount-minor') as $a) {
                $sum += (int) $a->nodeValue;
            }
            $this->assertSame($row['total']->minor(), $sum, $row['name']);
            $this->assertSame($row['total']->format(), trim($x->query('//*[@data-list-total]')->item(0)->textContent));
        }

        $this->assertSame('Health savings (HSA)', Account::query()->find($medical['by_account'][2]['account_id'])->name);
    }
}
