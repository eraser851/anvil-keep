<?php

namespace Tests\Feature\Plan;

use App\Attachments\AttachmentService;
use App\History\Action;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\DebtPlan;
use App\Models\DebtTerm;
use App\Models\Goal;
use App\Models\HistoryEntry;
use App\Models\PlannedItem;
use App\Models\TaxPayment;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Planner;
use App\Plan\Debt\Terms;
use App\Plan\Goals\GoalService;
use App\Sample\SampleHousehold;
use App\Support\DateOnly;
use App\Taxes\PaymentService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.4: removing the sample household removes the goals whose money is in
 * its accounts and the one-time items in them (they hold its accounts), and
 * keeps a goal recorded by hand, which is the person's own. It removes the
 * debt plans with a debt in its accounts, the one tracked and one set aside,
 * with their snapshots, and its accounts' terms (step 9). Files attached to
 * its transactions go with them, from the data folder too (step 10).
 */
class SampleRemovalTest extends TestCase
{
    use LoadsTheSample;
    use MakesReceipts;
    use RunsOnEngines;

    public function test_the_sample_goes_with_its_goals_and_one_time_items(): void
    {
        $this->loadTheSample();
        $savings = Account::query()->where('name', 'Joint Savings')->sole();
        $checking = Account::query()->where('name', 'Everyday Checking')->sole();
        $trip = app(GoalService::class)->add(['name' => 'Trip', 'target' => Money::of('1500'), 'money' => Goal::EARMARK, 'account_id' => $savings->id]);
        app(GoalService::class)->addEntry($trip, '2026-10-01', Money::of('400'));
        app(GoalService::class)->add(['name' => 'Laptop', 'target' => Money::of('900'), 'money' => Goal::BY_HAND]);
        app(PlannedItems::class)->add(['date' => '2026-11-18', 'account_id' => $checking->id, 'amount' => Money::of('-212'), 'name' => 'Car registration']);

        app(SampleHousehold::class)->remove();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(['Laptop'], Goal::query()->pluck('name')->all());
        $this->assertSame(0, PlannedItem::query()->count());
    }

    public function test_the_sample_goes_with_its_debt_plans_and_terms(): void
    {
        $this->loadTheSample();
        $planner = app(Planner::class);
        $today = DateOnly::today()->format('Y-m-d');
        $owed = $planner->owedToday($today);
        $this->assertNotSame([], $owed, 'the sample has debts');

        foreach ($owed as $c) {
            $planner->saveTerms($c['account'], new Terms(1999, InterestMethod::Daily, MinimumRule::Fixed, minimumAmount: Money::of('40')));
        }

        // A plan kept, then another: the first is set aside, both hold the sample's accounts.
        $planner->keep($planner->draft([], $today));
        $planner->keep($planner->draft(['order' => 'avalanche'], $today));
        $this->assertSame(['archived', 'active'], DebtPlan::query()->orderBy('id')->pluck('status')->all());

        app(SampleHousehold::class)->remove();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, DebtPlan::query()->count());
        $this->assertSame(0, DB::table('debt_plan_debts')->count());
        $this->assertSame(0, DebtTerm::query()->count());
    }

    public function test_the_sample_goes_with_its_attachments_and_their_files(): void
    {
        $this->loadTheSample();
        $transactions = Transaction::query()->orderBy('id')->limit(2)->get();
        $files = $this->attachTheThreeReceipts($transactions[0]);
        // The same PDF on a second transaction is one stored file, used twice.
        app(AttachmentService::class)->add($transactions[1], 'warranty-copy.pdf', $files['given']['pdf']);
        $paths = array_map(fn (string $hash): string => $this->storedPath($hash), [$files['jpeg']->sha256, $files['png']->sha256, $files['pdf']->sha256]);

        foreach ($paths as $path) {
            $this->assertFileExists($path);
        }

        // The confirmation says the files go too.
        $this->get(route('sample.remove'))->assertOk()
            ->assertSeeText('4 files you attached to its transactions, deleted from the data folder;');

        $this->delete(route('sample.destroy'))->assertRedirect();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, Attachment::query()->count());

        foreach ($paths as $path) {
            $this->assertFileDoesNotExist($path);
        }

        $this->assertSame([], $this->storedHashes());
    }

    public function test_a_payment_recorded_from_a_sample_transaction_stays_unlinked_and_its_history_says_so(): void
    {
        $this->loadTheSample();
        $paidBy = Transaction::query()->where('amount_minor', '<', 0)->orderBy('id')->firstOrFail();
        $payment = app(PaymentService::class)->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => 'October', 'paid_on' => $paidBy->date->format('Y-m-d'), 'amount' => $paidBy->amount()->negated()], $paidBy);

        $this->delete(route('sample.destroy'))->assertRedirect();

        // The payment is the person's: it stays, with its amount, linked to nothing, and says why.
        $payment->refresh();
        $this->assertNull($payment->transaction_id);
        $this->assertSame(-$paidBy->amount_minor, $payment->amount_minor);
        $entry = HistoryEntry::query()->where('action', Action::TAX_PAYMENT_UNLINKED)->where('subject_type', 'tax_payment')->where('subject_id', $payment->id)->sole();
        $this->assertSame('transaction', $entry->old_values['why']);
        $this->assertSame($paidBy->id, $entry->old_values['transaction_id']);
    }
}
