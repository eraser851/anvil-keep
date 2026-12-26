<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\PlannedItem;
use App\Models\RecurringItem;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\Event;
use App\Recurring\RecurringService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 8: Plan › Cash flow and Budget › Bills' additions on screen
 * (mockups XM16 to XM21, XM42 and XM43) with the fixture's figures: the
 * chart's sentence, the low point, the days with something on them, the
 * warning on Wallet cash and its cause, the cards with no payment item and
 * "Add its payment" (the amount never filled in), the overdue YMCA assumed
 * tomorrow and then skipped, 90 days added up, every day, the line's form;
 * Bills with "Ends on", the skipped Spotify and the one-time Car
 * registration; no account included. No advice wording.
 */
class CashFlowScreensTest extends TestCase
{
    use BuildsThePlan;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_cash_flow_and_bills_show_the_fixtures_figures(): void
    {
        $this->buildThePlan();
        $chk = $this->accounts['chk'];
        $cash = $this->accounts['cash'];

        $page = $this->get(route('cash-flow'))->assertOk()
            ->assertSee('<nav class="subnav" aria-label="Plan">', false)
            ->assertSee('Everyday Checking: the lowest end-of-day balance is $3,518.21 on November 11, 2026; the cushion is $250.00.')
            ->assertSeeInOrder(['Today', '$4,218.36', 'End of Oct 24', 'Lowest', '$3,518.21', 'November 11, 2026', 'In 30 days', '$5,292.01', 'November 23, 2026', 'Cushion', '$250.00', 'Not crossed'])
            ->assertSee('Travel Rewards Visa and Oakline Home store card have no payment item,')
            ->assertSee('so their $1,284.57 and $860.00 aren')
            ->assertSee('Riverside YMCA: overdue since Oct 20, assumed tomorrow.')
            ->assertSee('Wallet cash: Nov 22, $24.23, below your cushion of $25.00.')
            ->assertSee('From everyday spending (no bill that day): $4.06 a day from the last 90 days')
            ->assertSee('ATM top-ups are transfers and aren')
            ->assertSeeInOrder(['Oct 25, 2026', 'Riverside YMCA', 'Overdue since Oct 20, assumed tomorrow', '−$68.00', '−$43.83', '$4,106.53'])
            ->assertSeeInOrder(['Nov 1, 2026', 'Maple Court Apartments', '−$1,850.00'])
            ->assertSeeInOrder(['Nov 11, 2026 (lowest)', 'Nothing expected', '−$43.83', '$3,518.21'])
            ->assertSeeInOrder(['Nov 18, 2026', 'Car registration', 'One-time', '−$212.00'])
            ->assertSee('Everyday spending is −$3,944.62 over 90 days, spread evenly: $43.83 a day, give or take a cent.')
            ->assertSee('−$3,944.62 for Everyday Checking and −$365.50 for Wallet cash')
            ->assertSee('3 transfers out of the included accounts in the last 90 days, $1,900.00')
            ->assertDontSee('Further out is less certain');
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(2, $doc->query('//figure[@class="chart"]//svg[@role="img"]/title[starts-with(., "Everyday Checking: the lowest end-of-day balance is $3,518.21")]')->length);
        $this->assertSame(2, $doc->query('//svg//line[@class="cushion"]')->length, 'the cushion is drawn dashed, wide and narrow');
        $this->assertSame(1, $doc->query('//ul[@class="legend"]/li[contains(., "Your cushion, $250.00")]')->length, 'and named');
        $this->assertSame(1, $doc->query('//a[contains(@href, "/budget/bills/new") and contains(@href, "kind=transfer")][contains(., "Add its payment")][contains(., "Travel Rewards Visa")]')->length);
        $this->assertNoAdvice($page->getContent());

        // Wallet cash: the warning's day is listed with the lowest.
        $this->get(route('cash-flow', ['account' => $cash->id]))->assertOk()
            ->assertSee('Wallet cash: the lowest end-of-day balance is $20.17 on November 23, 2026; the cushion is $25.00.')
            ->assertSeeInOrder(['Cushion', '$25.00', 'Crossed on Nov 22'])
            ->assertSeeInOrder(['Nov 22, 2026', 'Nothing expected', '−$4.06', '$24.23', 'Nov 23, 2026 (lowest)', '$20.17'])
            ->assertSee('A cash account is left out of the warning unless this is on');

        // 90 days, all added up.
        $this->get(route('cash-flow', ['account' => 'all', 'days' => 90, 'shown' => 1, 'everyday' => 1]))->assertOk()
            ->assertSee('Further out is less certain:')
            ->assertSee('Everyday Checking and Wallet cash, added up: the lowest end-of-day balance is $3,587.11 on November 11, 2026.')
            ->assertSeeInOrder(['Wallet cash lowest', '−$223.50', 'January 22, 2027'])
            ->assertSeeInOrder(['Every day, added up', 'Oct 25, 2026', '$4,106.53', '$137.94', '$4,244.47']);

        // Everyday spending off, and every day.
        $this->get(route('cash-flow', ['account' => $chk->id, 'days' => 30, 'shown' => 1]))->assertOk()
            ->assertSee('the lowest end-of-day balance is $3,898.60 on October 27, 2026')->assertSee('Everyday spending is switched off.');
        $every = $this->get(route('cash-flow', ['account' => $chk->id, 'every' => 1]))->assertOk()->assertSee('Every day');
        $this->assertSame(30, $this->xpath($this->htmlDocument($every->getContent()))->query('//ul[@class="event-list"]/li')->length);

        // "Add its payment": the card's terms give the date and a minimum for reference; the amount is empty.
        $add = $this->get(route('bills.create', ['kind' => 'transfer', 'transfer' => $this->accounts['visa']->id, 'name' => 'Travel Rewards Visa payment']))->assertOk()
            ->assertSee('Travel Rewards Visa has no payment item')
            ->assertSee('the minimum worked out from its terms for November is $35.00');
        $form = $this->xpath($this->htmlDocument($add->getContent()));
        $this->assertSame('2026-11-21', $form->query('//input[@name="next"]')->item(0)->getAttribute('value'), 'its due day, the 21st, from its terms');
        $this->assertSame('', $form->query('//input[@name="amount"]')->item(0)->getAttribute('value'), 'the amount is never filled in');
        $this->assertSame((string) $this->accounts['visa']->id, $form->query('//select[@name="transfer"]/optgroup/option[@selected]')->item(0)->getAttribute('value'));

        // The overdue YMCA: "Skip this one".
        $ymca = RecurringItem::query()->where('name', 'Riverside YMCA')->sole();
        $this->get(route('cash-flow.overdue', ['item' => $ymca->id, 'date' => '2026-10-20']))->assertOk()
            ->assertSee('Riverside YMCA, expected Oct 20, −$68.00, hasn')
            ->assertSee('Nov 20 stays.');
        $this->post(route('cash-flow.overdue.store', $ymca), ['date' => '2026-10-20', 'what' => 'paid'])->assertSessionHasErrors('paid_by');
        $this->post(route('cash-flow.overdue.store', $ymca), ['date' => '2026-10-20', 'what' => 'skip'])->assertRedirect(route('cash-flow'));
        $this->get(route('cash-flow'))->assertOk()->assertDontSee('Riverside YMCA: overdue')
            ->assertSee('the lowest end-of-day balance is $3,586.21 on November 11, 2026');

        // The line: the cushion and the warning.
        $this->post(route('cash-flow.line', $chk), ['cushion' => '-5', 'warn' => '1'])->assertSessionHasErrors('cushion');
        $this->post(route('cash-flow.line', $chk), ['cushion' => '4,000.00', 'warn' => '1', 'back' => ['account' => $chk->id]])->assertRedirect(route('cash-flow', ['account' => $chk->id]));
        $this->get(route('cash-flow', ['account' => $chk->id]))->assertSee('Everyday Checking: Oct 27, $3,835.11, below your cushion of $4,000.00.')->assertSee('From Mastercard autopay that day.');

        // Bills: "Ends on", Spotify's November 8 skipped (then Dec 8), "Skip this one", the one-time item.
        $bills = $this->get(route('bills.index'))->assertOk()
            ->assertSeeInOrder(['Riverside Piano Studio', 'Ends on Dec 31, 2026'])
            ->assertSeeInOrder(['Spotify', 'next', 'Nov 8', 'skipped', 'then Dec 8', 'Undo'])
            ->assertSee('Skip this one')
            ->assertSeeInOrder(['One-time items', 'Car registration', 'Transportation', 'Nov 18, 2026', 'Everyday Checking', '−$212.00', 'Link the payment']);
        $this->assertNoAdvice($bills->getContent());
        $spotify = RecurringItem::query()->where('name', 'Spotify')->sole();
        $this->post(route('bills.unskip', $spotify), ['date' => '2026-11-08'])->assertRedirect();
        $this->assertFalse(app(RecurringService::class)->isSkipped($spotify, '2026-11-08'));
        $this->post(route('bills.skip', $spotify), ['date' => '2026-11-08'])->assertRedirect();
        $this->post(route('bills.skip', $spotify), ['date' => '2026-11-09'])->assertSessionHasErrors('form');

        $piano = RecurringItem::query()->where('name', 'Riverside Piano Studio')->sole();
        $this->assertSame('2026-12-31', $this->xpath($this->htmlDocument($this->get(route('bills.edit', $piano))->assertOk()->getContent()))->query('//input[@name="ends_on"]')->item(0)->getAttribute('value'));

        // The one-time item: linked to what paid it, it is done and leaves cash flow.
        $registration = PlannedItem::query()->sole();
        $this->get(route('planned.link', $registration))->assertOk()->assertSee('Car registration');
        $this->post(route('planned.store'), ['name' => 'School trip', 'date' => '2026-11-20', 'account' => $chk->id, 'direction' => 'out', 'amount' => '45.00'])->assertRedirect(route('bills.index'));
        $this->get(route('cash-flow', ['account' => $chk->id]))->assertSeeInOrder(['Nov 20, 2026', 'School trip', 'One-time', '−$45.00']);
    }

    public function test_two_or_more_overdue_on_a_day_are_one_row_that_opens_and_none_is_lost(): void
    {
        $this->buildThePlan();
        $squash = static fn ($n): string => trim(preg_replace('/\s+/', ' ', $n->textContent));

        // One overdue stays a row of its own.
        $this->get(route('cash-flow'))->assertOk()->assertDontSee('day-more');

        // Three weeks on with nothing imported: many are assumed tomorrow.
        $this->at('2026-11-14 12:00');
        $chk = $this->accounts['chk'];
        $day = app(CashFlow::class)->project('2026-11-14')->account($chk->id)->days[0];
        $waiting = array_values(array_filter($day['events'], static fn (Event $e): bool => $e->kind === Event::OVERDUE));
        $others = array_values(array_filter($day['events'], static fn (Event $e): bool => $e->kind !== Event::OVERDUE));
        $this->assertGreaterThan(3, count($waiting));

        foreach ([['account' => $chk->id], ['account' => $chk->id, 'every' => 1]] as $query) {
            $x = $this->xpath($this->htmlDocument($this->get(route('cash-flow', $query))->assertOk()->getContent()));

            // The table's row: closed, saying how many, with the day's own figures outside the fold.
            $row = $x->query('//table//tr[@class="day-row" or starts-with(@class, "day-row ")]');
            $this->assertSame(1, $row->length);
            $row = $row->item(0);
            $this->assertSame(1, $x->query('.//details[not(@open)]', $row)->length);
            $this->assertSame(count($waiting).' expected dates not seen yet, assumed tomorrow', $squash($x->query('.//summary', $row)->item(0)));
            $this->assertSame([$day['everyday']->format(), $day['end']->format()], array_map($squash, iterator_to_array($x->query('./td[position() > 1]', $row))));

            // Every one of them is there, in the table and in a phone's list, with its date and amount.
            $want = array_map(static fn (Event $e): string => $e->name.$e->note().$e->amount->format(), $waiting);
            $this->assertSame($want, array_map($squash, iterator_to_array($x->query('.//details//li', $row))));
            $this->assertSame($want, array_map($squash, iterator_to_array($x->query('//ul[@class="event-list"]//li[@class="day-fold"]/details[not(@open)]//li'))));

            // What else that day has follows it, in rows of its own.
            $next = array_map($squash, iterator_to_array($x->query('./following-sibling::tr[position() <= '.count($others).'][@class="same-day"]/td[1]', $row)));
            $this->assertSame(array_map(static fn (Event $e): string => $e->name.$e->note(), $others), $next);
        }
    }

    public function test_with_no_account_included_it_asks_which(): void
    {
        $this->at('2026-10-24 12:00');
        $savings = $this->account('Savings', AccountKind::Savings, '100.00', '2026-01-01');

        $this->get(route('cash-flow'))->assertOk()->assertSee('Choose the accounts you pay from')->assertSee('Accounts counted');
        $this->post(route('cash-flow.accounts'), ['in_cash_flow' => [$savings->id]])->assertRedirect(route('cash-flow'));
        $this->get(route('cash-flow'))->assertOk()->assertSee('Savings: the lowest end-of-day balance is $100.00 on October 25, 2026; the cushion is $0.00.');
    }

    private function assertNoAdvice(string $html): void
    {
        $text = mb_strtolower(strip_tags($html));

        foreach (['recommend', 'you should', 'we suggest', 'advice', 'try to', 'aim for'] as $words) {
            $this->assertStringNotContainsString($words, $text, "\"{$words}\" would be advice");
        }
    }
}
