<?php

namespace Tests\Feature\Screens;

use App\Models\RecurringDismissal;
use App\Models\RecurringItem;
use App\Models\Transaction;
use App\Recurring\Rhythm;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Budget › Bills, What repeats and Spending › Subscriptions (Keep 0.2, plan
 * decisions V8 to V10; mockups bills, bills-list, recurring, subscriptions
 * and their empty states), with the sample household, to the cent.
 */
class BillsScreensTest extends TestCase
{
    use LoadsTheSample;
    use RunsOnEngines;

    public function test_octobers_calendar_its_list_and_the_next_30_days(): void
    {
        $this->loadTheSample();

        $grid = $this->get(route('bills.index'))->assertOk()
            ->assertSee('Review what Keep found (1)')
            ->assertSeeInOrder([
                'Next 30 days', '$2,583.66', '12 bills and subscriptions',
                'Transfers', '$641.23', 'Car loan payment and Mastercard autopay',
                'Money in', '$6,368.44', 'Expected Oct 29 and Nov 12',
                'Not seen yet', '1', 'Riverside YMCA, due Oct 20',
            ])
            ->assertSee('<table class="calendar">', false)
            ->assertSee('aria-current="date"', false)
            ->assertSeeInOrder(['Brightline Logistics', '+$3,184.22', 'Paid Oct 1'])
            ->assertSeeInOrder(['PG&amp;E', 'about $113.41', 'Paid Oct 6, $112.07'], false)
            ->assertSeeInOrder(['Riverside YMCA', '$68.00', 'Not seen yet'])
            ->assertSeeInOrder(['Mastercard autopay', 'about $251.76', 'Due']);

        // Below 900 px the list shows instead of the grid (VM10): both are on the page.
        $grid->assertSee('class="on-wide"', false)->assertSee('class="on-narrow"', false);

        $this->get(route('bills.index', ['view' => 'list']))->assertOk()
            ->assertDontSee('<table class="calendar">', false)
            ->assertSeeInOrder(['Oct 1, 2026', 'Brightline Logistics', 'Income', '+$3,184.22', 'Paid Oct 1'])
            ->assertSeeInOrder(['Oct 14, 2026', 'Car loan payment', 'Transfer', '$389.47', 'Paid Oct 14'])
            ->assertSeeInOrder(['The next 30 days', 'Oct 27, 2026', 'Mastercard autopay', 'Nov 23']);
    }

    public function test_what_repeats_proposes_interest_twice_a_month_and_remembers_a_dismissal(): void
    {
        $this->loadTheSample();

        $this->get(route('recurring.index'))->assertOk()
            ->assertSee('1 that repeats')
            ->assertSee('Interest Paid, twice a month, about $10.92, next around Oct 31')
            ->assertSeeInOrder(['Income', 'Income › Interest', 'Emergency Fund', 'seen 23 times since Nov 15, 2025'])
            ->assertSee('What Keep left out, and why')
            ->assertSee('Hulu (stopped after Jun 3, 2026) and Riverside Kids Club Afterschool (stopped after May 4, 2026): ended.')
            ->assertSeeInOrder(['Already on your bills', '19 items']);

        $this->post(route('recurring.confirm'), ['payee' => 'Interest Paid', 'direction' => 'in'])->assertRedirect(route('recurring.index'));
        $interest = RecurringItem::query()->where('payee', 'Interest Paid')->sole();
        $this->assertSame([Rhythm::TwiceAMonth, '15,31', '2026-10-31', 1092, true, RecurringItem::INCOME], [$interest->rhythm, $interest->month_days, $interest->next_date->format('Y-m-d'), $interest->amount_minor, $interest->about, $interest->kind]);
        $this->get(route('recurring.index'))->assertSee('Nothing new that repeats');

        $interest->delete();
        $this->post(route('recurring.dismiss'), ['payee' => 'Interest Paid', 'direction' => 'in', 'rhythm' => 'twice-a-month'])->assertRedirect(route('recurring.index'));
        $this->assertSame(1, RecurringDismissal::query()->count());
        $this->get(route('recurring.index'))->assertDontSee('Interest Paid, twice a month');
    }

    public function test_subscriptions_cost_a_year_and_a_month_with_their_flags(): void
    {
        $this->loadTheSample();

        $this->get(route('subscriptions'))->assertOk()
            ->assertSeeInOrder([
                'A year', '$1,540.48', '7 subscriptions',
                'A month', '$128.37', 'The yearly total over 12',
                'Price rises', '1', 'Spotify, July 8',
                'To review', '1', 'Riverside YMCA',
            ])
            ->assertSeeInOrder(['Spotify', 'Price rise: $10.99 to $11.99 on Jul 8', 'monthly', '$11.99', '$11.99', '$143.88'])
            ->assertSeeInOrder(['Riverside YMCA', 'Review: you flagged it', 'Not seen yet: due Oct 20', '$68.00', '$816.00'])
            ->assertSeeInOrder(['PlayStation Plus', 'every three months', '$24.99', '$8.33', '$99.96'])
            ->assertSeeInOrder(['Amazon Prime', 'every year', '$139.00', '$11.58', '$139.00'])
            ->assertSeeInOrder(['Total', '$128.37', '$1,540.48'])
            ->assertSeeInOrder(['Cancelled (1)', 'Hulu', '$7.99 monthly, last paid Jun 3, 2026, marked cancelled Jun 20, 2026. Not counted in the totals.']);
    }

    public function test_a_regular_transfer_added_by_hand_and_an_item_cancelled(): void
    {
        $this->loadTheSample();
        $chk = $this->sampleAccount('Everyday Checking');
        $sav = $this->sampleAccount('Joint Savings');

        $this->get(route('bills.create'))->assertOk()->assertSee('A transfer to another account');
        $this->post(route('bills.store'), [
            'name' => 'Savings', 'kind' => 'transfer', 'account' => $chk->id, 'transfer' => $sav->id,
            'rhythm' => 'monthly', 'amount' => '400.00', 'next' => '2026-11-04',
        ])->assertRedirect(route('bills.index'));

        $item = RecurringItem::query()->where('name', 'Savings')->sole();
        $this->assertSame([-40000, $sav->id, null], [$item->amount_minor, $item->transfer_account_id, $item->category_id]);
        $this->get(route('bills.index', ['month' => '2026-11', 'view' => 'list']))->assertSeeInOrder(['Nov 4, 2026', 'Savings', 'Transfer', '$400.00']);

        $netflix = RecurringItem::query()->where('name', 'Netflix')->sole();
        $this->post(route('bills.cancel', $netflix))->assertRedirect(route('subscriptions'));
        $this->get(route('subscriptions'))->assertSeeInOrder(['A year', '$1,354.60', '6 subscriptions'])->assertSee('Cancelled (2)');
    }

    public function test_a_payment_that_is_gone_is_expected_again_until_it_is_back(): void
    {
        $this->loadTheSample();
        $chk = $this->sampleAccount('Everyday Checking');
        $pge = RecurringItem::query()->where('name', 'PG&E')->sole();
        $this->assertSame('2026-11-06', $pge->next_date->format('Y-m-d'));

        // Deleted (as an undone import would remove it): October's bill is not seen yet again.
        $this->delete(route('transactions.destroy', $this->sampleTransaction('2026-10-06', 'PG&E')))->assertRedirect(route('accounts.show', $chk));
        $this->assertSame('2026-10-06', $pge->refresh()->next_date->format('Y-m-d'));
        $this->get(route('bills.index'))->assertOk()
            ->assertSeeInOrder(['Not seen yet', '2', 'PG&amp;E, due Oct 6 and Riverside YMCA, due Oct 20'], false)
            ->assertDontSee('Paid Oct 6, $112.07');

        // Back (added by hand): paid again, and the next date moves on.
        $this->post(route('transactions.store'), ['account' => $chk->id, 'date' => '2026-10-06', 'direction' => 'out', 'amount' => '112.07', 'payee' => 'PG&E'])->assertRedirect();
        $this->assertSame('2026-11-06', $pge->refresh()->next_date->format('Y-m-d'));
        $this->get(route('bills.index'))->assertSeeInOrder(['Not seen yet', '1', 'Riverside YMCA, due Oct 20'])->assertSee('Paid Oct 6, $112.07');
    }

    public function test_a_transfer_that_paid_a_bill_and_is_unlinked_no_longer_pays_it(): void
    {
        $this->loadTheSample();
        $chk = $this->sampleAccount('Everyday Checking');
        $loan = RecurringItem::query()->where('name', 'Car loan payment')->sole();
        $this->assertSame('2026-11-14', $loan->next_date->format('Y-m-d'));
        $payment = Transaction::query()->where('account_id', $chk->id)->where('date', '2026-10-14')->where('amount_minor', -38947)->sole();
        $other = $payment->peer;
        $this->assertSame($loan->transfer_account_id, $other->account_id);

        // Unlinked: the payment stays (the loan's side, which Keep added, goes with the
        // link), but it is no transfer now, so October's payment is not seen yet.
        $this->post(route('transactions.unlink', $payment))->assertRedirect();
        $this->assertNull($payment->refresh()->transfer_peer_id);
        $this->assertFalse(Transaction::query()->whereKey($other->id)->exists());
        $this->assertSame('2026-10-14', $loan->refresh()->next_date->format('Y-m-d'));
        $this->get(route('bills.index', ['view' => 'list']))->assertOk()
            ->assertSeeInOrder(['Oct 14, 2026', 'Car loan payment', 'Transfer', '$389.47', 'Not seen yet'])
            ->assertDontSee('Paid Oct 14');

        // A transfer again: paid again, and the next date moves on.
        $this->post(route('transactions.transfer.store', $payment), ['to' => $other->account_id, 'other' => 'add'])->assertRedirect(route('transactions.edit', $payment));
        $this->assertSame('2026-11-14', $loan->refresh()->next_date->format('Y-m-d'));
        $this->get(route('bills.index', ['view' => 'list']))->assertSeeInOrder(['Oct 14, 2026', 'Car loan payment', 'Transfer', '$389.47', 'Paid Oct 14']);
    }

    public function test_the_empty_states_before_anything_repeats(): void
    {
        $this->get(route('bills.index'))->assertOk()->assertSee('No bills yet')->assertSee('class="illustration"', false);
        $this->get(route('recurring.index'))->assertOk()->assertSee('Nothing repeats yet')->assertSee('three times (twice for a yearly one)');
        $this->get(route('subscriptions'))->assertOk()->assertSee('No subscriptions yet')->assertSee('Add one by hand');
        $this->get(route('rules.index'))->assertOk()->assertSee('No rules yet')->assertSee('Nothing becomes a rule until you say so.');
    }
}
