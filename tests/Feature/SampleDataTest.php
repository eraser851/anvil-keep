<?php

namespace Tests\Feature;

use App\Balances\Balances;
use App\Budget\BudgetService;
use App\Categories\CategoryService;
use App\Models\Account;
use App\Models\BudgetAmount;
use App\Models\Category;
use App\Models\HistoryEntry;
use App\Models\Import;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\SampleRow;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Recurring\Detector;
use App\Recurring\RecurringService;
use App\Rules\RuleService;
use App\Sample\SampleHousehold;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * Sample data (Keep 0.2, plan decision V11): the Moreno household's twelve
 * months, loaded in one step on an install with no accounts, with every
 * figure the twelve-month fixture's; removed in one step, exactly what it
 * added.
 */
class SampleDataTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        Carbon::setTestNow(Carbon::parse('2026-10-24 12:00', 'UTC'));
    }

    public function test_the_sample_is_the_twelve_month_fixture_itself(): void
    {
        $data = SampleHousehold::data();

        $this->assertSame($this->yearData(), $data['year']);
        $this->assertSame($this->household(), $data['october']);
    }

    public function test_the_sample_loads_with_the_fixtures_figures(): void
    {
        $sample = app(SampleHousehold::class);
        $this->assertTrue($sample->canLoad());
        $sample->load();
        $this->assertTrue($sample->isLoaded());
        $this->assertFalse($sample->canLoad());

        $expected = $this->yearExpected();
        $balances = app(Balances::class);
        $byName = Account::query()->get()->keyBy('name');

        foreach ($this->household()['accounts'] as $row) {
            $this->assertSame($expected['balances']['2026-10-24'][$row['key']], $balances->on($byName[$row['name']], '2026-10-24')->minor(), "{$row['name']} today");
        }

        $this->assertSame(10, Account::query()->count());
        $this->assertSame(1035, Transaction::query()->whereIn('account_id', Account::query()->whereNull('archived_at')->select('id'))->count());
        $this->assertSame(38, Import::query()->count());

        $budget = app(BudgetService::class);
        foreach ($expected['budget'] as $month => $figures) {
            $view = $budget->month($month);
            $this->assertSame($figures['budgeted'], $view->budgeted, $month);

            if ($figures['budgeted']) {
                $this->assertSame([$figures['total_budgeted'], $figures['total_actual_budgeted'], $figures['total_left'], $figures['total_out']], [$view->totalBudgeted->minor(), $view->totalSpent->minor(), $view->totalLeft->minor(), $view->totalOut->minor()], $month);
            }
        }

        foreach ($expected['envelope'] as $month => $figures) {
            if ($figures['envelope']) {
                $this->assertSame($figures['to_assign'], $budget->envelope($month)->toAssign->minor(), "To assign in {$month}");
            }
        }

        $recurring = app(RecurringService::class);
        $this->assertSame(154048, $recurring->subscriptions('2026-10-24')['yearly']->minor());
        $this->assertSame(array_column($expected['calendar_october'], 'status'), array_column($recurring->calendar('2026-10-01', '2026-10-31', '2026-10-24'), 'status'));
        $this->assertCount(14, app(Detector::class)->analyze('2026-10-24')['proposals']);
        $this->assertSame(19, RecurringItem::query()->count());
        $this->assertSame(14, Rule::query()->count());

        // The rules show what they would have set: Costco's rule names its transactions.
        $counts = app(RuleService::class)->counts('2025-10-24');
        $costco = Rule::query()->where('name', 'Costco')->sole();
        $this->assertGreaterThan(0, $counts[$costco->id] ?? 0);
        $this->assertArrayNotHasKey(Rule::query()->where('name', 'Fuel')->sole()->id, $counts, 'a rule that is off sets nothing');

        // Video rentals is the category the sample added, retired.
        $this->assertTrue(Category::query()->where('name', 'Video rentals')->sole()->isRetired());
    }

    public function test_removing_it_deletes_exactly_what_it_added(): void
    {
        app(CategoryService::class)->installStarterSet();
        $before = $this->counts();

        $sample = app(SampleHousehold::class);
        $sample->load();
        $summary = $sample->summary();
        $this->assertSame([10, 8, 2, 1035, 38, 14, 19, 8], [$summary['accounts'], $summary['open'], $summary['archived'], $summary['transactions'], $summary['imports'], $summary['rules'], $summary['recurring'], $summary['moves']]);
        $this->assertSame(['Fun › Video rentals, retired'], $summary['categories']);
        $this->assertSame(10, $summary['budget_months']);

        $sample->remove();

        $after = $this->counts();
        unset($after['activity_history'], $before['activity_history']);
        $this->assertSame($before, $after);
        $this->assertSame(1, HistoryEntry::query()->where('action', 'sample.removed')->count());
        $this->assertFalse($sample->isLoaded());
        $this->assertTrue($sample->canLoad());
    }

    public function test_it_is_never_loaded_over_real_accounts(): void
    {
        $this->buildTheHousehold();

        $this->expectException(KeepException::class);
        app(SampleHousehold::class)->load();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'accounts' => Account::query()->count(),
            'transactions' => Transaction::query()->count(),
            'splits' => TransactionSplit::query()->count(),
            'imports' => Import::query()->count(),
            'categories' => Category::query()->count(),
            'budget_amounts' => BudgetAmount::query()->count(),
            'rules' => Rule::query()->count(),
            'recurring' => RecurringItem::query()->count(),
            'sample_rows' => SampleRow::query()->count(),
            'activity_history' => HistoryEntry::query()->count(),
        ];
    }
}
