<?php

namespace Tests\Feature\Screens;

use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * A split transaction and its rebalance step (Keep 0.2, plan decision V4;
 * mockups transaction-split and transaction-rebalance), Home's summary (VM16)
 * and the sample data from first run to removal (V11; mockups home-first-run,
 * home-sample and sample-remove).
 */
class SplitAndSampleScreensTest extends TestCase
{
    use BuildsTheHousehold;
    use LoadsTheSample;
    use RunsOnEngines;

    public function test_splitting_costco_then_rebalancing_after_the_amount_changes(): void
    {
        $this->buildTheHousehold();
        $costco = Transaction::query()->where('payee', 'Costco')->sole();
        $groceries = $this->category('Food › Groceries');
        $household = $this->category('Shopping › Household');

        $this->get(route('transactions.split', $costco))->assertOk()
            ->assertSee('Split into categories')
            ->assertSee('value="213.58"', false)
            ->assertSee('Left to split: <strong>$0.00</strong>', false);

        // Lines that don't add up are refused, with the difference.
        $this->put(route('transactions.update', $costco), $this->form($costco, '213.58', [[$groceries->id, '168.59', ''], [$household->id, '40.00', 'Electric kettle']]))
            ->assertSessionHasErrors(['form' => 'The lines add up to $208.59, not the transaction\'s $213.58: short by $4.99. Change a line so they add up exactly.']);

        $this->put(route('transactions.update', $costco), $this->form($costco, '213.58', [[$groceries->id, '168.59', ''], [$household->id, '44.99', 'Electric kettle']]))
            ->assertRedirect(route('transactions.edit', $costco))->assertSessionHas('status', 'Split into 2 lines.');

        $this->assertSame([[$groceries->id, -16859], [$household->id, -4499]], TransactionSplit::query()->orderBy('position')->get()->map(fn ($l) => [$l->category_id, $l->amount_minor])->all());
        $this->assertNull($costco->refresh()->category_id);

        // Spending counts each line in its own category.
        $october = app(Balances::class)->spendingMonth(2026, 10);
        $lines = collect($october->out)->mapWithKeys(fn ($t) => [$t->label() => $t->amount->format()]);
        $this->assertSame(['$732.81', '$150.39'], [$lines['Food › Groceries'], $lines['Shopping › Household']]);
        $this->assertSame('$5,152.23', $october->totalOut->format());

        $this->get(route('transactions.edit', $costco))->assertOk()
            ->assertSee('Undo the split')
            ->assertSeeInOrder(['What the split changes', 'Food › Groceries', '$732.81', '($777.80 before)', 'Shopping › Household', '$150.39', '($105.40 before)'])
            ->assertSee('Split into Food › Groceries');
        $this->get(route('spending', ['category' => $household->id]))->assertSee('Costco')->assertSee('Split');

        // The amount corrected to $231.58: the lines are $18.00 short, so Keep asks where it goes.
        $this->put(route('transactions.update', $costco), $this->form($costco, '231.58', [[$groceries->id, '168.59', ''], [$household->id, '44.99', 'Electric kettle']]))
            ->assertRedirect(route('transactions.rebalance', [$costco, 'amount' => '231.58', 'direction' => 'out']));
        $this->assertSame(-21358, $costco->refresh()->amount_minor, 'nothing is saved until the lines add up');

        $this->get(route('transactions.rebalance', [$costco, 'amount' => '231.58', 'direction' => 'out']))->assertOk()
            ->assertSee('The amount changed from $213.58 to $231.58.')
            ->assertSee('$18.00 short')
            ->assertSeeInOrder(['On Food › Groceries', 'the largest line', 'It becomes $186.59.', 'On Shopping › Household', 'It becomes $62.99.', 'On a new line that needs a category', 'I\'ll change the lines myself'], false);

        $this->post(route('transactions.rebalance.store', $costco), ['amount' => '231.58', 'direction' => 'out', 'rebalance' => 'line-0'])
            ->assertRedirect(route('transactions.edit', $costco));
        $this->assertSame([-23158, [-18659, -4499]], [$costco->refresh()->amount_minor, TransactionSplit::query()->orderBy('position')->pluck('amount_minor')->all()]);

        // A transfer can't be split; undoing the split puts the whole amount in the largest line's category.
        $transfer = Transaction::query()->whereNotNull('transfer_peer_id')->firstOrFail();
        $this->get(route('transactions.split', $transfer))->assertRedirect(route('transactions.edit', $transfer));

        $this->post(route('transactions.unsplit', $costco))->assertRedirect(route('transactions.edit', $costco));
        $this->assertSame([$groceries->id, 0], [$costco->refresh()->category_id, TransactionSplit::query()->count()]);
        $this->assertSame(Action::TRANSACTION_UNSPLIT, History::of('transaction', $costco->id)->first()->action);
    }

    public function test_sample_data_from_first_run_to_removal_with_homes_summary(): void
    {
        $this->at('2026-10-24 12:00');

        $this->get(route('home'))->assertOk()->assertSee('Look around with sample data');
        $this->post(route('sample.store'))->assertRedirect(route('home'));
        $this->assertSame(10, Account::query()->count());

        $this->get(route('home'))->assertOk()
            ->assertSee('Sample data.')
            ->assertSee('Remove sample data')
            ->assertSeeInOrder(['Cash', '$25,015.48', 'Credit cards', "\u{2212}\$1,602.97", 'Net worth', '$11,953.20'])
            ->assertSeeInOrder(['October', 'The month\'s budget', '$5,075.98', 'spent of', '$5,780.00', 'budgeted'], false)
            ->assertSee('$2,295.18 left, with what rolled over from September.')
            ->assertSeeInOrder(['Over:', 'Fun › Entertainment', 'by $26.25.'])
            ->assertSeeInOrder(['What needs doing', 'Riverside YMCA not seen yet', 'Expected', 'Oct 20', '$68.00', 'Due in the next 7 days', 'Oct 27', 'Mastercard autopay', 'Transfer', 'about $251.76', 'Oct 28', 'Disney+', '$9.99'])
            ->assertSee('Paycheck expected Oct 29: +$3,184.22');

        // The banner is on every page, and adding an account or importing asks to remove it first.
        $this->get(route('spending'))->assertSee('Sample data.');
        $this->get(route('appearance.edit'))->assertSee('Sample data');
        $this->get(route('accounts.create'))->assertRedirect(route('sample.remove'));
        $this->get(route('imports.create'))->assertRedirect(route('sample.remove'));

        $this->get(route('sample.remove'))->assertOk()
            ->assertSee('Remove the sample household?')
            ->assertSee('10 accounts (8 open, 2 archived) and their 1,035 transactions;')
            ->assertSee('38 imports, with their rows;')
            ->assertSee('the category it added (Fun › Video rentals, retired);')
            ->assertSee('the budgets of 10 months, 8 moves between categories, 14 rules and 19 bills, subscriptions and paychecks;');

        $this->delete(route('sample.destroy'))->assertRedirect(route('home'));
        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, Transaction::query()->count());
        $this->get(route('home'))->assertOk()->assertDontSee('Sample data.')->assertSee('Welcome to Anvil Keep')->assertSee('Look around with sample data');
    }

    /**
     * The transaction form with split lines.
     *
     * @param  list<array{0: int, 1: string, 2: string}>  $lines
     * @return array<string, mixed>
     */
    private function form(Transaction $t, string $amount, array $lines): array
    {
        return [
            'account' => $t->account_id, 'date' => $t->date->format('Y-m-d'), 'direction' => 'out', 'amount' => $amount,
            'payee' => $t->payee, 'memo' => (string) $t->memo,
            'lines' => array_map(fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => $l[2]], $lines),
        ];
    }
}
