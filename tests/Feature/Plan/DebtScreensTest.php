<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\DebtPlan;
use App\Models\DebtTerm;
use App\Models\HistoryEntry;
use App\Models\Transaction;
use App\Plan\Debt\StatementBalance;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 9: Plan › Debt on screen (mockups XM23 to XM34) with the
 * fixture's figures: the plan tracked from September 30 before its first
 * month ends; a new plan from October 24 with the three orders side by side
 * and minimums only, the chart's sentence and its table, your own order moved
 * with buttons, the schedule month by month; keeping it (the old plan set
 * aside and listed); the store card's page with its promotion and terms;
 * planned against actual on November 1 and December 1, with the missed Visa
 * payment and the car loan's statement balance brought in through the helper.
 * No advice wording anywhere.
 */
class DebtScreensTest extends TestCase
{
    use BuildsThePlan;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    /** Words that would be advice, which Plan never uses (X17). */
    private const ADVICE = ['recommend', 'you should', 'we suggest', 'advice', 'try to', 'aim for', 'experts', 'best order'];

    public function test_the_planner_shows_the_fixtures_figures(): void
    {
        $this->buildThePlan();
        $id = fn (string $key): int => $this->accounts[$key]->id;

        // The plan tracked from September 30: on October 24 its first month hasn't ended.
        $tab = $this->get(route('plan.debt'))->assertOk()
            ->assertSee('<nav class="subnav" aria-label="Plan">', false)
            ->assertSee('The plan started September 30, 2026: snowball, Everyday Cash Mastercard, Travel Rewards Visa and Car loan, $564.47 a month. As of October 24, 2026.')
            ->assertSee('the plan started Sep 30, 2026, so October is its first month.')
            ->assertSee('The first month ends Oct 31, 2026.')
            ->assertSeeInOrder(['A month', '$564.47', 'Debt-free, as planned', 'May 2029', '32 months', 'Interest, as planned', '$1,474.00'])
            ->assertSee('Start again from today');
        $doc = $this->xpath($this->htmlDocument($tab->getContent()));
        $this->assertSame(1, $doc->query('//nav[@aria-label="Plan"]//a[@aria-current="page"][.="Debt"]')->length);
        $this->assertNoAdvice($tab->getContent());

        // A new plan from October 24: the three orders side by side and minimums only.
        $query = ['shown' => 1, 'starts_on' => '2026-10-24', 'extra' => '200.00', 'debts' => array_map($id, ['visa', 'mc', 'car', 'rosa', 'store']), 'order' => 'snowball', 'own' => array_map($id, ['rosa', 'visa', 'store', 'mc', 'car'])];
        $new = $this->get(route('plan.debt.new', $query))->assertOk()
            ->assertSee('You are tracking Snowball from September 30, 2026.')
            ->assertSee('Month 1 is November 2026, the first full month after it. October 25 to 31 is not in the schedule and is not tracked: the plan starts from the balances at the end of the start day, and tracking begins with November 2026.')
            ->assertSee('November\'s minimums $594.47 + extra = $794.47 a month, fixed for the whole plan.', false)
            ->assertSeeInOrder(['Snowball', 'Your choice', 'Everyday Cash Mastercard → Oakline Home store card → Loan from Aunt Rosa → Travel Rewards Visa → Car loan', '$794.47', '26 months, Dec 2028', '$1,450.24', '$19,985.40'])
            ->assertSeeInOrder(['Avalanche', 'Everyday Cash Mastercard → Oakline Home store card → Travel Rewards Visa → Car loan → Loan from Aunt Rosa', '26 months, Dec 2028', '$1,410.93', '$19,946.09'])
            ->assertSeeInOrder(['Your own order', 'Loan from Aunt Rosa → Travel Rewards Visa → Oakline Home store card → Everyday Cash Mastercard → Car loan', '26 months, Dec 2028', '$1,502.24', '$20,037.40'])
            ->assertSeeInOrder(['Minimums only', '$594.47', 'Falls as each debt is paid off', '65 months, Mar 2032', '$3,140.27', '$21,675.43'])
            ->assertSee('Oakline Home store card: 0% until Mar 31, 2027, then 26.99%.')
            ->assertSee('If this promotion has deferred interest, ask your lender')
            ->assertSee('Oakline Home store card\'s rate can change: the plan takes 26.99% as constant.', false)
            ->assertSee('Snowball: debt-free in December 2028, after 26 months. Minimums only: debt-free in March 2032, after 65 months.')
            ->assertSeeInOrder(['Total owed at each month end', 'Nov 2026', '$17,852.58', '$18,052.58', 'Dec 2028', '$0.00', '$7,548.61', 'Jan 2029', 'Paid off', '$7,154.18', 'Mar 2032', 'Paid off', '$0.00'])
            ->assertSeeInOrder(['Move a debt up or down', 'Loan from Aunt Rosa', 'Travel Rewards Visa', 'Oakline Home store card', 'Everyday Cash Mastercard', 'Car loan'])
            ->assertSee('Keep this plan (Snowball, from Oct 24, 2026, $794.47 a month) and track it against your payments from November 2026. Snowball from September 30, 2026 is set aside, kept and listed.');
        $doc = $this->xpath($this->htmlDocument($new->getContent()));
        $this->assertSame(2, $doc->query('//figure[@class="chart"]//svg[@role="img"]/title[.="Snowball: debt-free in December 2028, after 26 months. Minimums only: debt-free in March 2032, after 65 months."]')->length);
        $this->assertSame(2, $doc->query('//svg//polyline[@class="line second"]')->length, 'minimums only, dotted, wide and narrow');
        $this->assertSame(1, $doc->query('//ul[@class="legend"]/li[contains(., "Minimums only")]/span[@class="swatch dotted"]')->length, 'and named');
        $this->assertSame(1, $doc->query('//button[@name="move"][@value="down-'.$id('rosa').'"][@aria-label="Move Loan from Aunt Rosa down"]')->length);
        $this->assertSame(0, $doc->query('//button[@name="move"][@value="up-'.$id('rosa').'"]')->length, 'the first has no Up');
        $this->assertNoAdvice($new->getContent());

        // Moving a debt with the buttons: your own order, chosen.
        $this->get(route('plan.debt.new', ['move' => 'down-'.$id('rosa')] + $query))->assertOk()
            ->assertSeeInOrder(['Your own order', 'Your choice', 'Travel Rewards Visa → Loan from Aunt Rosa → Oakline Home store card']);

        // The schedule, month by month.
        $schedule = $this->get(route('plan.debt.schedule', $query))->assertOk()
            ->assertSee('Worked out, not kept yet.')
            ->assertSeeInOrder(['A month', '$794.47', 'Minimums $594.47 + $200.00 extra', 'Debt-free', 'December 2028', '26 months', 'Interest', '$1,450.24', 'Paid in all', '$19,985.40', 'The last month needs $123.65'])
            ->assertSeeInOrder(['When each debt is paid off', 'Everyday Cash Mastercard: December 2026', 'Oakline Home store card: March 2027', 'Loan from Aunt Rosa: May 2027', 'Travel Rewards Visa: August 2027', 'Car loan: December 2028'])
            ->assertSee('For example, November 2026\'s Everyday Cash Mastercard interest: $318.40 × 27.49% ÷ 365 × 30 days = 7.194…, so $7.19.')
            ->assertSeeInOrder(['November 2026', 'Everyday Cash Mastercard', '$318.40', '$7.19', '$240.00', '$85.59', 'Oakline Home store card (promotional rate)', '$860.00', '$0.00', '$30.00', '$830.00'])
            ->assertSeeInOrder(['Travel Rewards Visa', '$1,284.57', '$24.27', '$35.00', '$1,273.84', 'Car loan', '$14,872.19', '$80.43', '$389.47', '$14,563.15', 'Nov 2026 in all', '$111.89', '$794.47', '$17,852.58'])
            ->assertSeeInOrder(['December 2028', 'Car loan (paid off)', '$122.98', '$0.67', '$123.65', '$0.00', 'Dec 2028 in all']);
        $x = $this->xpath($this->htmlDocument($schedule->getContent()));
        $this->assertSame(26, $x->query('//table[contains(@class, "sched-table")]/tbody')->length);

        // Its first twelve months are shown and the other fourteen open in place; none is there twice.
        $months = static fn (string $where): array => array_map(static fn ($th): string => trim($th->textContent), iterator_to_array($x->query($where.'//table[contains(@class, "sched-table")]/tbody/tr[1]/th')));
        $rest = '//details[not(@open)][summary[normalize-space()="Show all 26 months"]]';
        $this->assertCount(14, $months($rest));
        $this->assertSame(['November 2027', 'December 2028'], [$months($rest)[0], $months($rest)[13]]);
        $this->assertCount(26, array_unique($months('')));
        $this->assertSame('October 2027', $months('')[11]);

        // The table behind the chart starts closed with all of its months in it; the chart's link goes to its heading, outside the fold.
        $owed = $x->query('//details[@data-opens-for="owed-table"][not(@open)]');
        $this->assertSame(1, $owed->length);
        $this->assertSame('Show all 65 months', trim($x->query('./summary', $owed->item(0))->item(0)->textContent));
        $this->assertSame(65, $x->query('.//tbody/tr', $owed->item(0))->length);
        $this->assertSame(1, $x->query('//h2[@id="owed-table"][not(ancestor::details)]')->length);
        $this->assertSame(1, $x->query('//a[@href="#owed-table"][normalize-space()="The table, with every value"]')->length);

        // Keeping it: the old plan is set aside and listed; tracking begins with November.
        $this->post(route('plan.debt.store'), $query)->assertRedirect(route('plan.debt'))
            ->assertSessionHas('status', 'Kept the plan: Snowball from October 24, 2026, $794.47 a month.');
        $this->assertSame(['archived', 'active'], DebtPlan::query()->orderBy('id')->pluck('status')->all());
        $kept = DebtPlan::query()->where('status', 'active')->sole();
        $this->assertSame([79447, 20000, '2026-10-24', 'snowball'], [$kept->budget_minor, $kept->extra_minor, $kept->starts_on->format('Y-m-d'), $kept->strategy]);
        $this->assertSame(array_map($id, ['mc', 'store', 'rosa', 'visa', 'car']), $kept->debts()->pluck('account_id')->map(fn ($v): int => (int) $v)->all());
        $this->assertSame(1, HistoryEntry::query()->where('action', 'debt_plan.started')->count());
        $this->get(route('plan.debt'))->assertOk()
            ->assertSee('The plan started October 24, 2026: snowball')
            ->assertSee('The first month ends Nov 30, 2026.')
            ->assertSeeInOrder(['Plans before this one', 'Snowball from September 30, 2026', '$564.47 a month']);
        $old = DebtPlan::query()->where('status', 'archived')->sole();
        $this->get(route('plan.debt.show', $old))->assertOk()->assertSee('kept, read-only.')
            ->assertSeeInOrder(['When each debt is paid off', 'Everyday Cash Mastercard: November 2026', 'Travel Rewards Visa: March 2027', 'Car loan: May 2029']);

        // The store card's page: its promotion, its terms, its place in the plan, November's minimum.
        $this->get(route('accounts.show', $this->accounts['store']))->assertOk()
            ->assertSee('0% until Mar 31, 2027, then 26.99%.')
            ->assertSeeInOrder(['Debt terms, as you typed them', 'Rate', '26.99% a year, worked daily', 'Promotion', '0% until Mar 31, 2027', 'Can change', 'Yes. The plan takes 26.99% as constant.', 'Minimum', '1% plus interest, at least $30.00', '($30.00 for November, worked out from them)', 'Due', 'The 25th', 'In your plan', 'Paid off March 2027, snowball, 2nd in its order'])
            ->assertSee("Update to the statement's balance", false);
        $this->get(route('accounts.show', $this->accounts['chk']))->assertOk()->assertDontSee('Debt terms, as you typed them');
    }

    public function test_tracking_shows_planned_against_actual_and_the_statement_balance(): void
    {
        $this->buildThePlan();
        $this->addTheThirteenthMonth(false);
        $car = $this->accounts['car'];

        // November 1: October only; the car loan looks ahead by a month's interest.
        $this->at('2026-11-01 09:00');
        $page = $this->get(route('plan.debt'))->assertOk()
            ->assertSee('As of November 1, 2026.')
            ->assertSee('Car loan: ahead by $82.54, but no interest is recorded on it.')
            ->assertSeeInOrder(['Planned against actual', 'October 2026', 'Travel Rewards Visa', 'Behind by $819.86', '+$465.00', '$551.14', '$1,371.00', '$35.00', '$500.00', '$1,296.09'])
            ->assertSeeInOrder(['Everyday Cash Mastercard', 'Ahead by $107.65', '+$178.40', '$117.64', '$9.99', '$140.00', '$318.40', '$76.63'])
            ->assertSeeInOrder(['Car loan', 'Ahead by $82.54', 'As planned', '$14,954.73', '$14,872.19', '$389.47', '$389.47', '—'])
            ->assertSee('Travel Rewards Visa in October says both: it paid +$465.00 against the plan ($500.00 against $35.00) and is behind by balance, because of $1,296.09 of new spending.');
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(1, $doc->query('//a[@href="'.route('accounts.statement', $car).'"][.="Update to the statement\'s balance"]')->length);
        $this->assertNoAdvice($page->getContent());

        // December 1: the statement's balance, worked out, then added.
        $this->at('2026-12-01 09:00');
        $this->get(route('accounts.statement', $car))->assertOk()->assertSee('Work out the difference')->assertDontSee('Keep will add');
        $this->from(route('accounts.statement', $car))->post(route('accounts.statement.store', $car), ['balance' => '14,652.38', 'date' => '2026-11-30', 'step' => 'check'])
            ->assertRedirect(route('accounts.statement', $car));
        $this->get(route('accounts.statement', $car))->assertOk()
            ->assertSee("−\$169.66 on Nov 30, 2026, “Update to the statement's balance”, in Bills › Interest and fees.", false)
            ->assertSee('Keep has $14,482.72 owed at the end of Nov 30; the statement says $14,652.38.')
            ->assertSee('In the history as typed by you, '.auth()->user()->name.'.')
            ->assertSee('<input type="hidden" name="checked" value="-16966">', false);
        $this->assertSame(0, Transaction::query()->where('payee', StatementBalance::PAYEE)->count(), 'nothing is added until "Add it"');

        // A difference that changed since it was shown is shown again, not added.
        $this->from(route('accounts.statement', $car))->post(route('accounts.statement.store', $car), ['balance' => '14,652.38', 'date' => '2026-11-30', 'step' => 'add', 'checked' => '-100'])
            ->assertRedirect(route('accounts.statement', $car))->assertSessionHasErrors('form');
        $this->assertSame(0, Transaction::query()->where('payee', StatementBalance::PAYEE)->count());

        $this->post(route('accounts.statement.store', $car), ['balance' => '14,652.38', 'date' => '2026-11-30', 'step' => 'add', 'checked' => '-16966'])
            ->assertRedirect(route('accounts.show', $car))
            ->assertSessionHas('status', 'Added −$169.66 on Nov 30, 2026 in Interest and fees.');
        $added = Transaction::query()->where('payee', StatementBalance::PAYEE)->sole();
        $this->get(route('transactions.edit', $added))->assertOk()
            ->assertSee("Added with <q>Update to the statement's balance</q> in Car loan: −\$169.66 on November 30, 2026, the difference between the statement's balance, −\$14,652.38, and Keep's, −\$14,482.72.", false);

        // Planned against actual, October and November.
        $page = $this->get(route('plan.debt'))->assertOk()
            ->assertSee('As of December 1, 2026.')
            ->assertSee('Travel Rewards Visa: no payment in November. Behind by $1,154.71.')
            ->assertSee('Paid against planned: −$54.70 (the plan had $54.70, its minimum $35.00, due Nov 21).')
            ->assertSee('New spending in November: $330.56.')
            ->assertSee('1 credit of $40.00 (Nov 19) isn&#039;t counted as a payment.', false)
            ->assertDontSee('ahead by $82.54, but no interest')
            ->assertSeeInOrder(['November 2026', 'Travel Rewards Visa', 'Behind by $1,154.71', '−$54.70', '$506.85', '$1,661.56', '$54.70', '$0.00', '$330.56'])
            ->assertSeeInOrder(['Everyday Cash Mastercard', 'Behind by $46.14', '−$110.31', '$0.00', '$46.14', '$120.30', '$9.99', '$46.14'])
            ->assertSeeInOrder(['Car loan', 'Behind by $6.24', 'As planned', '$14,646.14', '$14,652.38', '$389.47', '$389.47'])
            ->assertSee('Car loan in November: the statement&#039;s balance was brought in on Nov 30 (one transaction of −$169.66, Interest and fees), so the actual balance is the lender&#039;s.', false);
        $this->assertSame(2, $this->xpath($this->htmlDocument($page->getContent()))->query('//table[contains(@class, "track-table")]/tbody')->length);
    }

    public function test_terms_the_empty_states_and_the_schedules_warnings(): void
    {
        $this->at('2026-10-24 12:00');
        $checking = $this->account('Checking', AccountKind::Checking, '500.00', '2026-01-01');
        $this->get(route('plan.debt'))->assertOk()->assertSee('No loans or cards with a balance')->assertSee('Your accounts');

        // Two debts, one with terms: "Add each debt's rate and minimum", and the plan form for the other.
        $card = $this->account('Card', AccountKind::Credit, '-900.00', '2026-01-01');
        $loan = $this->account('Family loan', AccountKind::Loan, '-1200.00', '2026-01-01');
        $this->get(route('plan.debt'))->assertOk()->assertSee("Add each debt's rate and minimum", false)->assertSee('0 of 2 have terms.')
            ->assertDontSee('Your debts and the monthly amount');

        // The terms form: refused with the reasons, then saved.
        $this->get(route('plan.debt.terms', $card))->assertOk()->assertSee('Rate a year (APR), %')->assertSee('Card, −$900.00 today');
        $this->from(route('plan.debt.terms', $card))->put(route('plan.debt.terms.store', $card), ['apr' => '22.9999', 'method' => 'daily', 'minimum' => 'percent', 'percent' => '', 'floor' => '', 'due_day' => '32', 'promo_apr' => '0'])
            ->assertRedirect(route('plan.debt.terms', $card));
        $form = $this->get(route('plan.debt.terms', $card))->assertOk()
            ->assertSee('Enter the rate a year as a percentage, such as 22.99, with up to three decimals.')
            ->assertSee('Enter the percentage, from 0 to 100, with up to three decimals.')
            ->assertSee('Enter the least it can be, such as 35.00 ($0.00 for none).')
            ->assertSee('Enter the due day, a number from 1 to 31, or leave it empty.')
            ->assertSee('Choose the promotion&#039;s last day, or leave both promotion fields empty.', false);
        $doc = $this->xpath($this->htmlDocument($form->getContent()));
        $this->assertSame('true', $doc->query('//input[@id="t-apr"]')->item(0)->getAttribute('aria-invalid'));
        $this->assertSame('t-apr-help t-apr-error', $doc->query('//input[@id="t-apr"]')->item(0)->getAttribute('aria-describedby'));

        $this->put(route('plan.debt.terms.store', $card), ['apr' => '22.99', 'method' => 'daily', 'minimum' => 'percent', 'percent' => '2', 'floor' => '35', 'due_day' => '21'])
            ->assertRedirect(route('plan.debt'))->assertSessionHas('status', 'Saved Card\'s terms: 22.99% a year, worked daily; minimum 2%, at least $35.00; due the 21st.');
        $this->assertSame([22990, 'daily', 'percent', 2000, 3500, 21], array_values(DebtTerm::query()->where('account_id', $card->id)->first()->only(['apr_milli', 'interest_method', 'minimum_rule', 'minimum_percent_milli', 'minimum_floor_minor', 'due_day'])));
        $this->assertSame(1, HistoryEntry::query()->where('action', 'account.debt_terms')->where('account_id', $card->id)->count());
        $this->put(route('plan.debt.terms.store', $loan), ['apr' => '5', 'method' => 'none', 'minimum' => 'fixed', 'amount' => '20.00', 'back' => 'account'])
            ->assertRedirect(route('accounts.show', $loan));
        $this->assertSame([0, 'none', 2000], array_values(DebtTerm::query()->where('account_id', $loan->id)->first()->only(['apr_milli', 'interest_method', 'minimum_minor'])), 'no interest keeps no rate');

        // Never paid off: the loan's $20.00 is fine, but a card whose minimum is below its interest never ends.
        DB::table('debt_terms')->where('account_id', $card->id)->update(['minimum_rule' => 'fixed', 'minimum_minor' => 1000, 'minimum_percent_milli' => null, 'minimum_floor_minor' => null]);
        $q = ['shown' => 1, 'debts' => [$card->id], 'extra' => '0'];
        $this->get(route('plan.debt', $q))->assertOk()->assertSee('At this payment, these debts are never paid off.')
            ->assertSee("The total owed hasn't fallen for 12 months running", false)->assertSeeInOrder(['Debt-free', 'Never, at this payment']);
        $this->get(route('plan.debt.schedule', $q))->assertOk()->assertSee('Card: not paid off at this payment')->assertSeeInOrder(['Debt-free', 'Never', 'At this payment']);

        // Refused choices: a start after today, a negative extra, no debt ticked.
        $this->get(route('plan.debt', ['shown' => 1, 'starts_on' => '2026-10-25', 'extra' => '-5', 'debts' => [$card->id]]))->assertOk()
            ->assertSee('A plan starts today or on a day before it')->assertSee('The extra amount is $0.00 or more.')->assertDontSee('The three orders side by side');
        $this->get(route('plan.debt', ['shown' => 1]))->assertOk()->assertSee('Choose at least one debt.');

        // A debt opened after the start date is left out, and says why.
        $this->get(route('plan.debt', ['shown' => 1, 'starts_on' => '2025-12-31', 'debts' => [$card->id, $loan->id]]))->assertOk()
            ->assertSee('Card is left out:')->assertSee('it opened on January 1, 2026, after the start date');

        // A debt in a plan can't be deleted; it can be archived.
        $this->post(route('plan.debt.store'), ['shown' => 1, 'debts' => [$loan->id]])->assertRedirect(route('plan.debt'));
        $this->from(route('accounts.edit', $loan))->delete(route('accounts.destroy', $loan))->assertSessionHasErrors();
        $this->assertNotNull($loan->fresh());
        unset($checking);
    }

    public function test_minimums_above_the_monthly_amount_are_marked(): void
    {
        $this->buildThePlan();
        $row = (array) DB::table('debt_terms')->where('account_id', $this->accounts['store']->id)->first();
        $plan = DebtPlan::query()->create(['name' => 'Snowball from October 24, 2026', 'strategy' => 'snowball', 'extra_minor' => 3000, 'budget_minor' => 6000, 'starts_on' => '2026-10-24', 'status' => DebtPlan::ARCHIVED]);
        DB::table('debt_plan_debts')->insert(['debt_plan_id' => $plan->id, 'account_id' => $this->accounts['store']->id, 'position' => 1, 'start_balance_minor' => 240000, ...array_diff_key($row, ['id' => true, 'account_id' => true, 'created_at' => true, 'updated_at' => true])]);

        $this->get(route('plan.debt.show', $plan))->assertOk()
            ->assertSee('13 months pay more than $60.00.')
            ->assertSee('above the fixed monthly amount: $68.06 in April 2027, the first of them.')
            ->assertSeeInOrder(['Marked months', '13', 'Apr 2027 to May 2028', 'Debt-free', 'September 2032', '71 months', 'Interest', '$1,891.98'])
            ->assertSeeInOrder(['April 2027, marked: the minimums, $68.06, are $8.06 more than $60.00 and are paid anyway', 'Oakline Home store card', '$2,100.00', '$46.59', '$68.06', '$2,078.53']);
    }

    private function assertNoAdvice(string $html): void
    {
        $text = mb_strtolower(strip_tags($html));

        foreach (self::ADVICE as $words) {
            $this->assertStringNotContainsString($words, $text, "\"{$words}\" would be advice");
        }
    }
}
