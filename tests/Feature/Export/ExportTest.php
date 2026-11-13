<?php

namespace Tests\Feature\Export;

use App\Accounts\AccountKind;
use App\Budget\BudgetService;
use App\Export\CsvWriter;
use App\Money\Money;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransferService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, getting your data out (plan decision W7; mockup question WM14):
 * transactions as CSV from the list with its filters or everything, by split
 * line or by transaction, formula-safe; budgets by month and categories.
 * The fixture's October file and its round trip are in
 * Tests\Feature\Reconcile\HouseholdReconciliationTest.
 */
class ExportTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_text_cell_that_could_run_as_a_formula_is_written_as_text(): void
    {
        foreach (['=SUM(A1)', '+1', '-2 coffees', '@home', "\tTabbed", "\rReturn"] as $risky) {
            $this->assertSame("'", CsvWriter::text($risky)[0] === '"' ? CsvWriter::text($risky)[1] : CsvWriter::text($risky)[0], $risky);
        }

        $this->assertSame('"\'=54.00 for three, Sunday"', CsvWriter::text('=54.00 for three, Sunday'));
        $this->assertSame('"Lunch, ""the usual"""', CsvWriter::text('Lunch, "the usual"'));
        $this->assertSame('" padded "', CsvWriter::text(' padded '));
        $this->assertSame("Food \u{203A} Groceries", CsvWriter::text("Food \u{203A} Groceries"));
        $this->assertSame('', CsvWriter::text(null));
    }

    public function test_transactions_by_split_line_or_by_transaction_with_both_sides_of_a_transfer(): void
    {
        $checking = $this->account('Test checking', AccountKind::Checking, '500.00');
        $savings = $this->account('Test savings', AccountKind::Savings);
        $groceries = $this->starter('Food › Groceries');
        $household = $this->starter('Shopping › Household');
        $shop = $this->typed($checking, '2026-02-10', '-60.00', 'Warehouse store', null, 'Big shop');
        app(SplitService::class)->split($shop, [new SplitLine($groceries->id, Money::of('-45.00')), new SplitLine($household->id, Money::of('-15.00'), 'Light bulbs')]);
        $this->typed($checking, '2026-02-11', '-3.50', '@Cafe', null, '-1 for the tip');
        app(TransferService::class)->add($checking, $savings, '2026-02-12', Money::of('100.00'));
        $this->typed($checking, '2026-03-01', '-9.99', 'Streaming');

        $file = $this->get(route('spending.export.file', ['what' => 'list', 'month' => '2026-02']))->assertOk();
        $this->assertSame('attachment; filename="keep-transactions-2026-02.csv"', $file->headers->get('Content-Disposition'));
        $lines = explode("\r\n", trim(substr((string) $file->getContent(), 3)));

        $this->assertSame('Date,Account,Payee,Bank text,Category,Memo,Amount,Currency,Transfer account,Reconciled,Transaction id,Split line,Bank id', $lines[0]);
        $this->assertSame([
            "2026-02-10,Test checking,Warehouse store,,Food \u{203A} Groceries,Big shop,-45.00,USD,,,{$shop->id},1,",
            "2026-02-10,Test checking,Warehouse store,,Shopping \u{203A} Household,Light bulbs,-15.00,USD,,,{$shop->id},2,",
        ], array_slice($lines, 1, 2));
        $this->assertStringStartsWith("2026-02-11,Test checking,'@Cafe,,,'-1 for the tip,-3.50,USD,", $lines[3]);
        // A transfer is in both of its accounts, each naming the other; the March row is filtered out.
        $this->assertStringContainsString(',Test checking,', $lines[4]);
        $this->assertStringContainsString(',-100.00,USD,Test savings,', $lines[4]);
        $this->assertStringContainsString(',Test savings,', $lines[5]);
        $this->assertStringContainsString(',100.00,USD,Test checking,', $lines[5]);
        $this->assertCount(6, $lines);

        // By transaction: a split is one row, "Split".
        $byTransaction = explode("\r\n", trim(substr((string) $this->get(route('spending.export.file', ['what' => 'list', 'month' => '2026-02', 'split' => 'transactions']))->getContent(), 3)));
        $this->assertSame("2026-02-10,Test checking,Warehouse store,,Split,Big shop,-60.00,USD,,,{$shop->id},,", $byTransaction[1]);
        $this->assertCount(5, $byTransaction);

        // The list's filters: one account, a search; and everything.
        $this->assertCount(2, explode("\r\n", trim(substr((string) $this->get(route('spending.export.file', ['what' => 'list', 'account' => $savings->id]))->getContent(), 3))));
        $this->assertCount(2, explode("\r\n", trim(substr((string) $this->get(route('spending.export.file', ['what' => 'list', 'q' => 'stream']))->getContent(), 3))));
        $everything = $this->get(route('spending.export.file', ['what' => 'all', 'month' => '2026-02']));
        $this->assertSame('attachment; filename="keep-transactions-all.csv"', $everything->headers->get('Content-Disposition'));
        $this->assertCount(7, explode("\r\n", trim(substr((string) $everything->getContent(), 3))));
    }

    public function test_the_export_page_starts_from_the_lists_filters_and_shows_the_first_lines(): void
    {
        $checking = $this->account('Test checking', AccountKind::Checking, '500.00');
        $this->typed($checking, '2026-02-11', '-3.50', 'Cafe', null, '=1+1');

        $this->get(route('spending', ['month' => '2026-02', 'account' => $checking->id]))->assertOk()
            ->assertSee(e(route('spending.export', ['account' => $checking->id, 'month' => '2026-02'])), false);

        $this->get(route('spending.export', ['account' => $checking->id, 'month' => '2026-02']))->assertOk()
            ->assertSee('Transactions shown in the list')
            ->assertSee('Test checking, February 2026: 1 transaction')
            ->assertSee('Every transaction')
            ->assertSee('Budgets by month')
            ->assertSee('One row per split line')
            ->assertSee('name="account" value="'.$checking->id.'"', false)
            ->assertSee('Date,Account,Payee,Bank text,Category,Memo,Amount', false)
            ->assertSee("2026-02-11,Test checking,Cafe,,,'=1+1,-3.50,USD");
    }

    public function test_budgets_by_month_and_categories(): void
    {
        $checking = $this->account('Test checking', AccountKind::Checking, '500.00', '2026-08-31');
        $groceries = $this->starter('Food › Groceries');
        $this->typed($checking, '2026-09-05', '-120.00', 'Grocer', $groceries);
        $this->typed($checking, '2026-10-05', '-80.00', 'Grocer', $groceries);
        $budget = app(BudgetService::class);
        $budget->setAmounts('2026-09', [$groceries->id => Money::of('100.00')]);
        $budget->setRollover($groceries, true);
        $this->travelTo('2026-10-24 12:00:00');

        $budgets = explode("\r\n", trim(substr((string) $this->get(route('spending.export.file', ['what' => 'budgets']))->assertOk()->getContent(), 3)));
        $this->assertSame('Month,Group,Category,Budgeted,Carried in,Spent,Left', $budgets[0]);
        $this->assertSame(['2026-09,Food,Groceries,100.00,0.00,120.00,-20.00', '2026-10,Food,Groceries,100.00,-20.00,80.00,0.00'], array_slice($budgets, 1));

        $categories = explode("\r\n", trim(substr((string) $this->get(route('spending.export.file', ['what' => 'categories']))->assertOk()->getContent(), 3)));
        $this->assertSame('Group,Name,Money in or out,Rolls over,Retired', $categories[0]);
        $this->assertContains('Food,Groceries,Money out,Yes,', $categories);
        $this->assertContains('Income,Paycheck,Money in,No,', $categories);
    }
}
