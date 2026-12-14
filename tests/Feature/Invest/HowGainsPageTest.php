<?php

namespace Tests\Feature\Invest;

use App\Invest\HoldingPeriod;
use App\Invest\Lots;
use App\Invest\Term;
use App\Models\Account;
use App\Models\Security;
use App\Money\Money;
use App\Money\Quantity;
use App\Support\Show;
use Carbon\CarbonImmutable;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 14: "How Keep works out gains" (plan section H and Y19, mockup YM41). The
 * page's worked figures are the code's (the holding-period cases are HoldingPeriod's, the two
 * roundings Quantity::shareOf()'s, and they equal the plan's hand-worked $601.31 / $901.96 and
 * $3,600.01 / $1,800.00); the six rules still to be confirmed are listed, the wash-sale lines
 * and the "not advice" footer are there, and it is linked from Gains' views, the summary and a
 * holding's page.
 */
class HowGainsPageTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    private static function iso(string $day): string
    {
        return CarbonImmutable::createFromFormat('!M j, Y', $day)->format('Y-m-d');
    }

    public function test_the_page_lists_the_rules_still_to_be_confirmed_and_keeps_its_wording(): void
    {
        $html = (string) $this->get(route('plan.investments.gains.how'))->assertOk()->getContent();
        $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));

        foreach ([
            'The holding period',
            'A buy\'s fee is added to its basis',
            'A sale\'s fee is taken from its proceeds',
            'Average cost: the oldest shares count first for the term',
            'Tax-advantaged accounts are left out of the summary',
            'Lots belong to one account and are not pooled',
        ] as $rule) {
            $this->assertStringContainsString($rule, $text, "The rule \"{$rule}\" is missing.");
        }

        $this->assertSame(6, substr_count($html, '<strong>Pending a preparer\'s confirmation.</strong>') + substr_count($html, '<strong>To be confirmed'));
        $this->assertStringContainsString('Wash sales are not worked out.', $text);
        $this->assertStringContainsString('Keep does not adjust for wash sales or other rules that can change a gain. Your broker\'s year-end form may differ.', $text);
        $this->assertStringContainsString('Keep records what you enter and does the arithmetic. It is not tax or investment advice.', $text);
        $this->assertStringContainsString('Cash in lieu comes from the earliest lot first', $text);

        // Nothing on it tells the reader what to do about their taxes.
        foreach (['you should', 'should claim', 'you must file', 'deduct', 'we recommend'] as $phrase) {
            $this->assertStringNotContainsStringIgnoringCase($phrase, $text, "The page says \"{$phrase}\".");
        }

        // Gains is current in the second row, and the page in Gains' own row.
        $xpath = $this->xpath($this->htmlDocument($html));
        $current = static fn (string $nav): array => array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($xpath->query("//nav[@aria-label=\"{$nav}\"]//a[@aria-current=\"page\"]")));
        $this->assertSame(['Gains'], $current('Investments'));
        $this->assertSame(['How Keep works out gains'], $current('Gains'));
    }

    public function test_the_worked_figures_are_the_codes_and_the_plans(): void
    {
        $html = (string) $this->get(route('plan.investments.gains.how'))->assertOk()->getContent();
        $xpath = $this->xpath($this->htmlDocument($html));
        $rows = [];

        foreach ($xpath->query('//section[@aria-labelledby="gh-term"]//tbody/tr') as $tr) {
            $rows[] = array_map(static fn (DOMElement $cell): string => trim($cell->textContent), iterator_to_array($xpath->query('./th|./td', $tr)));
        }

        $this->assertCount(12, $rows);
        $this->assertSame(['Feb 28, 2023', 'Feb 29, 2024', 'Feb 29, 2024', 'Short'], $rows[0]);
        $this->assertSame(['Feb 28, 2023', 'Feb 29, 2024', 'Mar 1, 2024', 'Long'], $rows[1]);
        $this->assertSame(['Feb 29, 2024', 'Feb 28, 2025', 'Feb 28, 2025', 'Short'], $rows[2]);
        $this->assertSame(['Feb 29, 2024', 'Feb 28, 2025', 'Mar 1, 2025', 'Long'], $rows[3]);

        foreach ($rows as [$acquired, $anniversary, $sold, $term]) {
            $a = self::iso($acquired);
            $this->assertSame($anniversary, Show::shortDay(HoldingPeriod::anniversary($a)));
            $this->assertSame($term, HoldingPeriod::term($a, self::iso($sold)) === Term::Long ? 'Long' : 'Short');
        }

        // The plan's worked roundings (section D), by the replay's own arithmetic.
        $this->assertSame('601.31', Quantity::of('4', 6)->shareOf(Money::of('1503.27'), Quantity::of('10', 6))->toPlainString());
        $this->assertSame('3600.01', Quantity::of('20', 6)->shareOf(Money::of('5400.01'), Quantity::of('30', 6))->toPlainString());
        foreach (['$1,503.27', '$601.31', '$901.96', '$5,400.01', '$3,600.01', '$1,800.00'] as $figure) {
            $this->assertStringContainsString($figure, $html);
        }
    }

    public function test_it_is_linked_from_gains_the_summary_and_a_holdings_page(): void
    {
        $how = route('plan.investments.gains.how');

        foreach (['plan.investments.gains', 'plan.investments.gains.unrealized', 'plan.investments.gains.summary', 'plan.investments.gains.received'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('href="'.$how.'"', false);
        }

        $this->get(route('plan.investments.gains.summary'))->assertOk()
            ->assertSee('href="'.$how.'#gh-term"', false)
            ->assertSee('how Keep works out the term');

        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();
        $account = Account::query()->findOrFail($ids['accounts']['brk']);
        $security = Security::query()->findOrFail($ids['securities']['QRTZ']);
        $this->get(route('plan.investments.holding', [$account, $security, 'date' => '2026-10-31']))->assertOk()
            ->assertSee('href="'.$how.'#gh-term"', false);
    }
}
