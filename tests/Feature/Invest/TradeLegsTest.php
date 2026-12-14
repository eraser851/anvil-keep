<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Lines;
use App\Categories\CategoryService;
use App\Invest\ActivityService;
use App\Invest\CashLegs;
use App\Invest\IncomeCategories;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Recurring\Detector;
use App\Support\KeepException;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * The trade-leg path (Keep 0.5, plan step 7, decision Y16) when an activity
 * is changed or removed, and what the rest of Keep may and may not do with
 * an activity's cash. The household's investments are added through
 * App\Invest\ActivityService into accounts of their own (no year under
 * them), then changed one way and another; after each change the activity's
 * rows are what it says, no mark is left naming an activity that is gone or
 * a row that is no longer a trade leg (CashLegs::problems() is empty), and a
 * refused change leaves everything as it was.
 */
class TradeLegsTest extends TestCase
{
    use RunsOnEngines;

    /** @var array{accounts: array<string, int>, securities: array<string, int>} */
    private array $ids;

    /** @var array<string, int> Keep's activity ids by the fixture's */
    private array $made;

    private function addTheInvestments(): void
    {
        app(CategoryService::class)->installStarterSet();
        $accounts = [];
        foreach ([...InvestFixture::invest()['new_accounts'], ['key' => 'hsa', 'name' => 'Health savings (HSA)', 'kind' => 'retirement', 'tax_advantaged' => true, 'opening_cash' => 500000, 'opened' => '2025-10-31', 'institution' => null]] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        $this->ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];
        $this->made = InvestFixture::addThroughKeep($this->ids);
    }

    /** @return list<array{int, int, bool, string|null}> an activity's rows: amount, id, trade leg, category */
    private function rowsOf(string $activity): array
    {
        $id = $this->made[$activity];
        $own = DB::table('investment_activities')->where('id', $id)->value('transaction_id');

        return Transaction::query()->with('category.group')->where(fn ($q) => $q->where('investment_activity_id', $id)->when($own !== null, fn ($q) => $q->orWhere('id', (int) $own)))
            ->orderBy('id')->get()->map(fn (Transaction $t): array => [$t->amount_minor, $t->id, $t->isTradeLeg(), $t->category?->label()])->all();
    }

    private function assertInStep(): void
    {
        $this->assertSame([], app(CashLegs::class)->problems());
        $this->assertSame(0, Transaction::query()->whereNotNull('investment_activity_id')->whereNotIn('investment_activity_id', DB::table('investment_activities')->select('id'))->count(), 'a mark naming no activity');
    }

    /** Everything an activity can change, to show a refused change changed nothing. */
    private function state(): array
    {
        return [
            DB::table('investment_activities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('transactions')->orderBy('id')->get(['id', 'account_id', 'date', 'amount_minor', 'investment_activity_id', 'category_id'])->map(fn ($r) => (array) $r)->all(),
            DB::table('lots')->count(),
            DB::table('sale_pieces')->count(),
        ];
    }

    public function test_changing_an_activity_changes_its_cash_in_place(): void
    {
        $this->addTheInvestments();
        $this->assertInStep();

        // The October QRTZ buy: $307.00 + $4.95. A new cost changes the same row.
        [[$amount, $row, $leg]] = $this->rowsOf('a36');
        $this->assertSame([-31195, true], [$amount, $leg]);
        app(ActivityService::class)->change($this->made['a36'], ['amount_minor' => 31000, 'fee_minor' => 0]);
        $this->assertSame([[-31000, $row, true, null]], $this->rowsOf('a36'));
        $this->assertInStep();

        // A dividend turned into a reinvested dividend: its row stays and a trade leg is added; and back.
        [[, $dividend]] = $this->rowsOf('a12');
        app(ActivityService::class)->change($this->made['a12'], ['kind' => 'reinvested_dividend', 'quantity' => '0.18']);
        $rows = $this->rowsOf('a12');
        $this->assertSame([1920, $dividend, false, 'Income › Dividends'], $rows[0]);
        $this->assertSame([-1920, true, null], [$rows[1][0], $rows[1][2], $rows[1][3]]);
        $legId = $rows[1][1];
        $this->assertInStep();
        app(ActivityService::class)->change($this->made['a12'], ['kind' => 'dividend', 'quantity' => null]);
        $this->assertSame([[1920, $dividend, false, 'Income › Dividends']], $this->rowsOf('a12'));
        $this->assertNull(Transaction::query()->find($legId));
        $this->assertInStep();

        // A sale turned into a dividend: the trade leg loses its mark and gains the category.
        [[, $sale]] = $this->rowsOf('a13');
        app(ActivityService::class)->change($this->made['a13'], ['kind' => 'dividend', 'quantity' => null, 'price' => null, 'amount_minor' => 2000, 'fee_minor' => null]);
        $this->assertSame([[2000, $sale, false, 'Income › Dividends']], $this->rowsOf('a13'));
        $this->assertNull(Transaction::query()->find($sale)->investment_activity_id);
        $this->assertInStep();

        // A category you give a dividend's row yourself stays through a change of the activity.
        $other = Category::query()->where('name', 'Other income')->firstOrFail();
        app(TransactionService::class)->edit(Transaction::query()->findOrFail($dividend), ['category_id' => $other->id]);
        app(ActivityService::class)->change($this->made['a12'], ['amount_minor' => 1950]);
        $this->assertSame([[1950, $dividend, false, 'Income › Other income']], $this->rowsOf('a12'));

        // A stand-alone fee's category, chosen again.
        $fees = Category::query()->where('name', 'Interest and fees')->firstOrFail();
        $this->assertSame('Bills › Interest and fees', $this->rowsOf('a16')[0][3]);
        app(ActivityService::class)->change($this->made['a16'], [], null, $other->id);
        $this->assertSame('Income › Other income', $this->rowsOf('a16')[0][3]);
        $this->assertNotSame($fees->id, $other->id);

        // An activity moved to another day and account takes its cash with it.
        app(ActivityService::class)->change($this->made['a42'], ['date' => '2026-09-29', 'account_id' => $this->ids['accounts']['ira']]);
        $row = Transaction::query()->findOrFail($this->rowsOf('a42')[0][1]);
        $this->assertSame(['2026-09-29', $this->ids['accounts']['ira']], [$row->date->format('Y-m-d'), $row->account_id]);
        $this->assertInStep();
    }

    public function test_removing_an_activity_removes_its_cash_and_leaves_no_mark(): void
    {
        $this->addTheInvestments();

        foreach (['a13', 'a19', 'a12', 'a16', 'a41'] as $activity) {
            $rows = array_column($this->rowsOf($activity), 1);
            $this->assertNotSame([], $rows);
            app(ActivityService::class)->remove($this->made[$activity]);
            $this->assertSame(0, Transaction::query()->whereIn('id', $rows)->count(), $activity);
            $this->assertSame(0, Transaction::query()->where('investment_activity_id', $this->made[$activity])->count(), $activity);
            $this->assertInStep();
        }

        // A transfer's two halves go together; the wallet's later send-back would then send coins it hasn't got.
        $before = $this->state();
        $this->assertRefused(fn () => app(ActivityService::class)->remove($this->made['a30']), 'more than');
        $this->assertSame($before, $this->state());
        app(ActivityService::class)->remove($this->made['a33']);
        $this->assertSame(0, DB::table('investment_activities')->whereIn('id', [$this->made['a33'], $this->made['a34']])->count());
        app(ActivityService::class)->remove($this->made['a30']);
        $this->assertSame(0, DB::table('investment_activities')->whereIn('id', [$this->made['a29'], $this->made['a30']])->count());
        $this->assertInStep();
    }

    public function test_a_refused_change_leaves_everything_as_it_was(): void
    {
        $this->addTheInvestments();
        $service = app(ActivityService::class);
        $before = $this->state();

        // The HLI buy of November 18, 2025: the August sale of 130 takes 10 of its shares.
        $this->assertRefused(fn () => $service->remove($this->made['a09']), 'more than');
        // A lot the chosen-lots sale of April 30, 2026 names.
        $this->assertRefused(fn () => $service->remove($this->made['a03']), 'chosen lots');
        // Selling more than is held.
        $this->assertRefused(fn () => $service->change($this->made['a13'], ['quantity' => '500']), 'more than');
        $this->assertRefused(fn () => $service->add(['account_id' => $this->ids['accounts']['brk'], 'kind' => 'sell', 'date' => '2026-10-20', 'security_id' => $this->ids['securities']['OBCO'], 'quantity' => '1', 'amount_minor' => 1000, 'fee_minor' => 0]), 'more than');
        // Cash dated on the account's opening day.
        $this->assertRefused(fn () => $service->add(['account_id' => $this->ids['accounts']['brk'], 'kind' => 'interest', 'date' => '2025-10-31', 'amount_minor' => 100]), 'opening balance');
        // A dividend of nothing, and a quantity with more places than its security has.
        $this->assertRefused(fn () => $service->add(['account_id' => $this->ids['accounts']['brk'], 'kind' => 'dividend', 'date' => '2026-10-20', 'security_id' => $this->ids['securities']['HLI']]), 'more than zero');
        $this->assertRefused(fn () => $service->add(['account_id' => $this->ids['accounts']['brk'], 'kind' => 'buy', 'date' => '2026-10-20', 'security_id' => $this->ids['securities']['HLI'], 'quantity' => '1.1234567', 'amount_minor' => 100]), 'decimal places');
        $this->assertRefused(fn () => $service->add(['account_id' => $this->ids['accounts']['exch'], 'kind' => 'transfer_out', 'date' => '2026-10-20']), 'both its halves');

        $this->assertSame($before, $this->state());
        $this->assertInStep();
    }

    public function test_an_activitys_cash_changes_only_with_the_activity(): void
    {
        $this->addTheInvestments();
        $transactions = app(TransactionService::class);
        $leg = Transaction::query()->findOrFail($this->rowsOf('a36')[0][1]);
        $dividend = Transaction::query()->findOrFail($this->rowsOf('a31')[0][1]);
        $checking = app(AccountService::class)->add('Checking', AccountKind::Checking, Money::ofMinor(100000), '2025-10-31');
        $groceries = Category::query()->where('name', 'Groceries')->firstOrFail();

        $this->assertRefused(fn () => $transactions->delete($leg), 'Remove or change the activity');
        $this->assertRefused(fn () => $transactions->delete($dividend), 'Remove or change the activity');
        $this->assertRefused(fn () => $transactions->edit($leg, ['amount' => Money::ofMinor(-100)]), 'Change the activity');
        $this->assertRefused(fn () => $transactions->edit($dividend, ['date' => '2026-09-16']), 'Change the activity');
        $this->assertRefused(fn () => $transactions->edit($leg, ['category_id' => $groceries->id]), 'takes no category');
        $this->assertRefused(fn () => app(TransferService::class)->markWithNewSide($leg, $checking), 'part of a transfer');
        $this->assertRefused(fn () => app(SplitService::class)->split($leg, [new SplitLine($groceries->id, Money::ofMinor(-20000)), new SplitLine($groceries->id, Money::ofMinor(-11195))]), 'can\'t be split');

        // Its payee and memo are yours; a dividend's category too.
        $transactions->edit($leg, ['payee' => 'Quartzline buy', 'memo' => 'October']);
        $transactions->edit($dividend, ['category_id' => $groceries->id]);
        $this->assertSame(['Quartzline buy', 'October'], [$leg->refresh()->payee, $leg->memo]);

        // Many at once: the trade leg is left as it was and counted.
        $result = $transactions->categorize([$leg->id], $groceries->id);
        $this->assertSame([0, 1], [$result['changed'], $result['trade_legs']]);
        $this->assertNull($leg->refresh()->category_id);
        $this->assertSame(0, Transaction::query()->needingCategory()->whereNotNull('investment_activity_id')->count());
        $this->assertInStep();
    }

    public function test_a_dangling_or_wrong_mark_is_found(): void
    {
        $this->addTheInvestments();
        $row = $this->rowsOf('a36')[0][1];

        DB::table('transactions')->where('id', $row)->update(['investment_activity_id' => 999999]);
        $problems = app(CashLegs::class)->problems();
        $this->assertContains("Transaction {$row} is marked as the cash of investment activity 999999, which is not there.", $problems);

        DB::table('transactions')->where('id', $row)->update(['investment_activity_id' => null]);
        $this->assertNotSame([], app(CashLegs::class)->problems());

        DB::table('transactions')->where('id', $row)->update(['investment_activity_id' => $this->made['a36'], 'amount_minor' => -1]);
        $this->assertSame(["Transaction {$row} is not the cash investment activity {$this->made['a36']} (buy) makes."], app(CashLegs::class)->problems());
    }

    public function test_dividends_and_interest_find_or_bring_back_their_categories(): void
    {
        $income = app(IncomeCategories::class);
        $categories = app(CategoryService::class);

        // An install with no categories at all: Income and both categories are added.
        $this->assertSame('Income › Dividends', $income->dividends()->label());
        $this->assertSame('Income › Interest', $income->interest()->label());
        $this->assertSame(2, Category::query()->count());

        // A retired one is brought back rather than made twice.
        $categories->retire($income->dividends());
        $this->assertFalse($income->dividends()->isRetired());
        $this->assertSame(1, Category::query()->where('name', 'Dividends')->count());
    }

    public function test_the_starter_set_has_dividends_and_trade_legs_are_out_of_the_one_summing_function(): void
    {
        app(CategoryService::class)->installStarterSet();
        $this->assertSame(['Paycheck', 'Interest', 'Dividends', 'Gifts received', 'Other income'], Category::query()->whereHas('group', fn ($q) => $q->where('name', 'Income'))->orderBy('position')->pluck('name')->all());

        $account = app(AccountService::class)->add('Brokerage', AccountKind::Brokerage, Money::ofMinor(100000), '2026-09-30');
        $security = DB::table('securities')->insertGetId(['symbol' => 'S', 'name' => 'Stock', 'type' => 'stock', 'scale' => 6, 'created_at' => '2026-10-01', 'updated_at' => '2026-10-01']);
        $service = app(ActivityService::class);
        $service->add(['account_id' => $account->id, 'kind' => 'buy', 'date' => '2026-10-02', 'security_id' => $security, 'quantity' => '10', 'amount_minor' => 50000, 'fee_minor' => 500]);
        $service->add(['account_id' => $account->id, 'kind' => 'dividend', 'date' => '2026-10-03', 'security_id' => $security, 'amount_minor' => 120]);
        $service->add(['account_id' => $account->id, 'kind' => 'sell', 'date' => '2026-10-04', 'security_id' => $security, 'quantity' => '4', 'amount_minor' => 22000, 'fee_minor' => 500]);

        $sums = app(Lines::class)->month('2026-10');
        $this->assertSame([app(IncomeCategories::class)->dividends()->id => 120], array_map(static fn (Money $m): int => $m->minor(), $sums->byCategory));
        $this->assertTrue($sums->uncategorizedIn->isZero());
        $this->assertTrue($sums->uncategorizedOut->isZero());
        // The account's own cash still counts every row: 1,000.00 - 505.00 + 1.20 + 215.00.
        $this->assertSame(71120, (int) Transaction::query()->where('account_id', $account->id)->sum('amount_minor') + 100000);
    }

    public function test_a_monthly_buy_is_not_taken_for_a_recurring_bill(): void
    {
        app(CategoryService::class)->installStarterSet();
        $account = app(AccountService::class)->add('Brokerage', AccountKind::Brokerage, Money::ofMinor(1000000), '2026-04-30');
        $security = DB::table('securities')->insertGetId(['symbol' => 'S', 'name' => 'Stock', 'type' => 'stock', 'scale' => 6, 'created_at' => '2026-05-01', 'updated_at' => '2026-05-01']);

        foreach (['2026-05-15', '2026-06-15', '2026-07-15', '2026-08-15', '2026-09-15', '2026-10-15'] as $day) {
            app(ActivityService::class)->add(['account_id' => $account->id, 'kind' => 'buy', 'date' => $day, 'security_id' => $security, 'quantity' => '2', 'amount_minor' => 10000, 'fee_minor' => 0]);
        }

        $found = app(Detector::class)->analyze('2026-10-24');
        $this->assertSame([], array_values(array_filter($found['proposals'], static fn ($p): bool => $p->payee === 'Buy S')));
        $this->assertSame([], array_values(array_filter($found['not_proposed'], static fn (array $n): bool => $n['payee'] === 'Buy S')));
        $this->assertSame(0, Transaction::query()->needingCategory()->count());
    }

    private function assertRefused(\Closure $change, string $words): void
    {
        try {
            $change();
        } catch (KeepException $e) {
            $this->assertStringContainsString($words, $e->getMessage());

            return;
        }

        $this->fail("Not refused; expected a refusal with \"{$words}\".");
    }
}
