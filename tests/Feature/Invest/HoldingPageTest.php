<?php

namespace Tests\Feature\Invest;

use App\Invest\HoldingDetail;
use App\Invest\Lots;
use App\Invest\Prices;
use App\Invest\SymbolsOnDays;
use App\Invest\Term;
use App\Models\Account;
use App\Models\Security;
use App\Money\Price;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, the single-holding page (plan section I, "A holding"; mockups
 * holding-lots and holding-average), against the fixture without changing it:
 * QRTZ in Harborview Brokerage on October 31, 2026 (first in, first out, four
 * open lots, a sale with chosen lots, March 31 at February 28's price) and
 * MWIDX there at average cost (the lots' own values add up to a cent less than
 * the holding's), as the mockups draw them; LNMG never priced; OBCO with its
 * basis missing; the links from Holdings; a day that isn't real; a holding the
 * account never had.
 */
class HoldingPageTest extends TestCase
{
    use RunsOnEngines;

    /** @var array{accounts: array<string, int>, securities: array<string, int>, activities: array<string, int>} */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'UTC'));
        $this->ids = InvestFixture::insert();
        app(Lots::class)->rebuild();

        $symbols = new SymbolsOnDays;
        foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
            $id = $symbols->find($symbol, $date);
            if ($id !== null) {
                app(Prices::class)->add($id, $date, Price::of($price));
            }
        }
    }

    private function holding(string $account, string $symbol, string $date = '2026-10-31'): array
    {
        return app(HoldingDetail::class)->of(Account::query()->findOrFail($this->ids['accounts'][$account]), Security::query()->findOrFail($this->ids['securities'][$symbol]), $date);
    }

    private function url(string $account, string $symbol, string $date = '2026-10-31'): string
    {
        return route('plan.investments.holding', [$this->ids['accounts'][$account], $this->ids['securities'][$symbol], 'date' => $date]);
    }

    public function test_a_holding_first_in_first_out_is_the_mockups(): void
    {
        $h = $this->holding('brk', 'QRTZ');
        $v = $h['value'];
        $this->assertSame(['40.000000', 249200, 203375, 45825, '22.5'], [$v->quantity->toPlainString(), $v->value->minor(), $v->basisOpen->minor(), $v->gain->minor(), $v->gainPercent]);
        $this->assertSame(
            [
                ['2024-06-03', '20.000000', 94460, 124600, 30140, Term::Long, '2025-06-03'],
                ['2025-03-31', '7.000000', 37128, 43610, 6482, Term::Long, '2026-03-31'],
                ['2025-04-30', '8.000000', 40592, 49840, 9248, Term::Long, '2026-04-30'],
                ['2026-10-13', '5.000000', 31195, 31150, -45, Term::Short, '2027-10-13'],
            ],
            array_map(static fn (array $l): array => [$l['lot']->acquiredOn, $l['lot']->quantityOpen->toPlainString(), $l['lot']->basisOpen->minor(), $l['value']->minor(), $l['gain']->minor(), $l['term'], $l['anniversary']], $h['lots']),
        );
        $this->assertSame(['Opening position, entered Oct 31, 2025', 'Bought'], [$h['lots'][0]['origin'], $h['lots'][3]['origin']]);
        $this->assertSame(['2025-12-19', ['2026-04-30']], [$h['fixed_on'], $h['chosen_sales']]);

        // Twelve points, Nov 30, 2025 to Oct 31, 2026, as the mockup's table.
        $this->assertSame(
            [
                ['2025-11-30', '60.000000', 331200, 299115, false], ['2025-12-31', '55.000000', 312675, 275500, false],
                ['2026-01-31', '55.000000', 315700, 275500, false], ['2026-02-28', '55.000000', 319550, 275500, false],
                ['2026-03-31', '55.000000', 319550, 275500, true], ['2026-04-30', '35.000000', 206150, 172180, false],
                ['2026-05-31', '35.000000', 207725, 172180, false], ['2026-06-30', '35.000000', 210700, 172180, false],
                ['2026-07-31', '35.000000', 212625, 172180, false], ['2026-08-31', '35.000000', 213850, 172180, false],
                ['2026-09-30', '35.000000', 216475, 172180, false], ['2026-10-31', '40.000000', 249200, 203375, false],
            ],
            array_map(static fn (array $m): array => [$m['date'], $m['value']->quantity->toPlainString(), $m['value']->value->minor(), $m['value']->basisOpen->minor(), $m['value']->oldPrice], $h['months']),
        );

        $this->get($this->url('brk', 'QRTZ'))->assertOk()
            ->assertSee('Quartzline Systems, stock, in Harborview Brokerage, values on October 31, 2026 at $62.30', false)
            ->assertSeeInOrder(['Quantity', '40', '.000000', 'In 4 open lots', 'Value', '$2,492.00', 'At $62.30, Oct 31', 'Open basis', '$2,033.75', 'What the open lots cost', 'Gain or loss', '+$458.25', '22.5% of the basis, not sold'], false)
            ->assertSee('How lots are used: first in, first out')
            ->assertSee('as the sale of Apr 30, 2026 did')
            ->assertSee('Fixed since the first sale, Dec 19, 2025.')
            ->assertSee("This is Keep's own rule, to keep the record simple; it is not a tax rule.", false)
            ->assertSeeInOrder(['Jun 3, 2024', 'Opening position, entered Oct 31, 2025', '20', '$944.60', '$1,246.00', '+$301.40', 'Long', 'One year on Jun 3, 2025'], false)
            ->assertSeeInOrder(['Oct 13, 2026', 'Bought', '5', '$311.95', '$311.50', '−$0.45', 'Short', 'One year on Oct 13, 2027'], false)
            ->assertSeeInOrder(['The holding', '40', '$2,033.75', '$2,492.00', '+$458.25', '22.5%'], false)
            ->assertSee('Term if sold on Oct 31')
            ->assertSee('QRTZ in Harborview Brokerage: worth $2,492.00 on Oct 31, 2026, from $3,312.00 on Nov 30, 2025.')
            ->assertSeeInOrder(['Mar 31, 2026', '$58.10', 'Price from Feb 28', '$3,195.50', '$2,755.00'], false)
            ->assertSeeInOrder(['Oct 31, 2025', 'Opening position', 'Basis $1,180.75', 'Dec 19, 2025', 'Sell', '1 piece: long +$43.40', 'Apr 30, 2026', 'Sell', '2 pieces: long +$43.70, short +$93.15; chosen lots', 'Oct 13, 2026', 'Buy', 'A new lot, basis $311.95'], false)
            ->assertSee('It is not tax or investment advice.')
            // Step 13: a directive written against a word ("priced@elseif") was printed as text.
            ->assertDontSee('@else', false)
            ->assertDontSee('oldPrice', false);
    }

    public function test_a_holding_at_average_cost_is_the_mockups(): void
    {
        $h = $this->holding('brk', 'MWIDX');
        $this->assertSame(['165.198708', 244990, 213910, 31080, '14.5'], [$h['value']->quantity->toPlainString(), $h['value']->value->minor(), $h['value']->basisOpen->minor(), $h['value']->gain->minor(), $h['value']->gainPercent]);
        $this->assertSame(
            [['2025-12-08', '56.305788', 72908, 83501, 10593], ['2026-04-06', '108.892920', 141002, 161488, 20486]],
            array_map(static fn (array $l): array => [$l['lot']->acquiredOn, $l['lot']->quantityOpen->toPlainString(), $l['lot']->basisOpen->minor(), $l['value']->minor(), $l['gain']->minor()], $h['lots']),
        );
        // The lots add up to a cent less than the holding: $2,449.89 against $2,449.90.
        $this->assertSame(244989, $h['lots'][0]['value']->minor() + $h['lots'][1]['value']->minor());
        $this->assertSame('2026-09-21', $h['fixed_on']);

        $this->get($this->url('brk', 'MWIDX'))->assertOk()
            ->assertSee('Average cost')
            ->assertSee('Lots, sharing the pool')
            ->assertSee('Fixed since the first sale, Sep 21, 2026.')
            ->assertSee('One pool, shared by quantity')
            ->assertSeeInOrder(['Dec 8, 2025', '56', '.305788', '$729.08', 'Its share of the pool', '$835.01', '+$105.93', 'Short', 'One year on Dec 8, 2026'], false)
            ->assertSeeInOrder(['The holding', '165', '.198708', '$2,139.10', '$2,449.90', '+$310.80', '14.5%'], false)
            ->assertSee('so it can differ from the lots\' sum by a cent', false);
    }

    public function test_never_priced_basis_missing_and_moved_in_lots(): void
    {
        // LNMG (renamed from LNTN on Aug 3, 2026): never priced, at cost, gain $0.00, no percent.
        $this->get($this->url('brk', 'LNTN'))->assertOk()
            ->assertSee('Lantern Mills Group')
            ->assertSee('At cost: never priced')
            ->assertDontSee('@else', false)
            ->assertSee('has never been priced, so it is valued at its cost.')
            ->assertSeeInOrder(['The holding', '20', '$410.00', '$410.00', 'At cost', '$0.00', '—'], false);

        // OBCO on Jan 31, 2026: a lot of unknown basis, so no basis, gain or percent for the holding.
        $h = $this->holding('brk', 'OBCO', '2026-01-31');
        $this->assertNull($h['value']->basisOpen);
        $this->get($this->url('brk', 'OBCO', '2026-01-31'))->assertOk()
            ->assertSee('Basis missing')->assertSee('Basis unknown')->assertSee('Not worked out');

        // The wallet's BTC came from the exchange: its lots keep their dates and say where they came from.
        $h = $this->holding('wal', 'BTC');
        $this->assertNotSame([], $h['lots']);
        foreach ($h['lots'] as $lot) {
            $this->assertStringContainsString('moved in from Coin exchange', $lot['origin']);
        }
    }

    public function test_holdings_links_each_row_and_the_page_refuses_what_it_cant_show(): void
    {
        $html = (string) $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.e($this->url('brk', 'QRTZ')).'"', $html);
        $this->assertStringContainsString('href="'.e($this->url('hsa', 'MWIDX')).'"', $html);

        // Before the first activity: nothing held, the activity still listed.
        $this->get($this->url('brk', 'QRTZ', '2025-10-01'))->assertOk()->assertSee('Nothing held on Oct 1, 2025')->assertSee('No lot was open on Oct 1, 2025.');

        $this->get(route('plan.investments.holding', [$this->ids['accounts']['brk'], $this->ids['securities']['QRTZ'], 'date' => '2026-02-30']))
            ->assertRedirect(route('plan.investments.holding', [$this->ids['accounts']['brk'], $this->ids['securities']['QRTZ']]))->assertSessionHasErrors('date');
        $this->get(route('plan.investments.holding', [$this->ids['accounts']['ira'], $this->ids['securities']['QRTZ']]))->assertNotFound();
        $this->get(route('plan.investments.holding', [$this->ids['accounts']['brk'], 999999]))->assertNotFound();
    }
}
