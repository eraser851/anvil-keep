<?php

namespace Tests\Feature;

use App\Balances\Balances;
use App\Balances\CategoryTotal;
use App\Budget\BudgetLine;
use App\Budget\BudgetService;
use App\Models\Account;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Recurring\Detector;
use App\Recurring\Proposal;
use App\Recurring\RecurringService;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * Keep 0.2 against the twelve-month fixture, to the cent (KEEP_0.2_PLAN.md,
 * "Done when"): every figure in HouseholdYear/expected.json that 0.2 counts,
 * worked out by Keep's own code and compared with what expectations.php
 * works out without it.
 *
 * - each month's money in and out by category, split lines in their own
 *   categories (the one summing function);
 * - each month's budget against actual, with rollover;
 * - envelope mode's "To assign" and every category's available amount;
 * - recurring detection: every recurring item, and nothing else;
 * - the subscriptions' monthly and yearly costs;
 * - October's bill calendar, the next 30 days, and Home's summary.
 *
 * The year is built once, so the checks share one test.
 */
class HouseholdYearPlansTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    private const TODAY = '2026-10-24';

    public function test_the_years_budgets_splits_recurring_items_and_calendar_add_up_to_the_hand_worked_figures(): void
    {
        $this->buildTheYear();
        $expected = $this->yearExpected();
        $keys = array_flip(array_map(fn (Account $a): int => $a->id, $this->accounts));

        // Detection, before anything is confirmed: every recurring item of the year, and nothing else.
        $analysis = app(Detector::class)->analyze(self::TODAY);
        $this->assertSame($expected['detection']['proposals'], array_map(fn (Proposal $p): array => [
            'payee' => $p->payee,
            'kind' => $p->kind,
            'category' => $p->category?->label(),
            'account' => $keys[$p->accountId],
            'rhythm' => $p->rhythm->value,
            'seen' => $p->seen,
            'first' => $p->first->format('Y-m-d'),
            'last' => $p->last->format('Y-m-d'),
            'amount' => $p->amount->minor(),
            'about' => $p->about,
            'next' => $p->next->format('Y-m-d'),
            'not_seen_yet' => $p->notSeenYet,
            'price_change' => $p->priceChange === null ? null : ['from' => $p->priceChange['from']->minor(), 'to' => $p->priceChange['to']->minor(), 'date' => $p->priceChange['date']->format('Y-m-d')],
        ], $analysis['proposals']), 'detection\'s proposals');
        $this->assertCount(14, $analysis['proposals']);

        // What it leaves out, and why (the fixture also lists three yearly ones seen once, which detection can't know).
        $left = array_values(array_filter($expected['detection']['not_proposed'], static fn (array $n): bool => $n['reason'] !== 'seen once'));
        $this->assertSame(
            array_map(static fn (array $n): array => array_intersect_key($n, array_flip(['payee', 'direction', 'seen', 'reason', 'rhythm', 'last'])), $left),
            $analysis['not_proposed'],
        );

        $this->addTheYearsPlans();
        $balances = app(Balances::class);
        $budget = app(BudgetService::class);

        // Each month's money in and out by category, split lines in their own categories.
        foreach ($expected['actuals'] as $month => $figures) {
            [$y, $m] = array_map('intval', explode('-', $month));
            $spending = $balances->spendingMonth($y, $m);
            $this->assertSame($this->linesOf($figures['out'], $figures['needs_category_out']), $this->linesFrom($spending->out), "money out in {$month}");
            $this->assertSame($this->linesOf($figures['in'], $figures['needs_category_in']), $this->linesFrom($spending->in), "money in in {$month}");
            $this->assertSame($figures['total_out'], $spending->totalOut->minor(), "total out in {$month}");
            $this->assertSame($figures['total_in'], $spending->totalIn->minor(), "total in in {$month}");
        }

        // Each month's budget against actual, with rollover.
        foreach ($expected['budget'] as $month => $figures) {
            $view = $budget->month($month);
            $this->assertSame($figures['budgeted'], $view->budgeted, "{$month} has a budget");

            if (! $figures['budgeted']) {
                continue;
            }

            $lines = [];
            foreach ($view->lines as $line) {
                $lines[$line->category->label()] = $this->budgetLine($line);
            }
            ksort($lines);
            $want = $figures['categories'];
            ksort($want);
            $this->assertSame($want, $lines, "the categories of {$month}");

            $groups = [];
            foreach ($view->groups() as $group) {
                $groups[$group['name']] = ['budgeted' => $group['budgeted']->minor(), 'available' => $group['available']->minor(), 'actual' => $group['spent']->minor(), 'left' => $group['left']->minor()];
            }
            ksort($groups);
            $wantGroups = $figures['groups'];
            ksort($wantGroups);
            $this->assertSame($wantGroups, $groups, "the groups of {$month}");

            $notBudgeted = [];
            foreach ($view->notBudgeted as $row) {
                $notBudgeted[$row['category']->label()] = $row['spent']->minor();
            }
            ksort($notBudgeted);
            $wantNot = $figures['not_budgeted'];
            ksort($wantNot);
            $this->assertSame($wantNot, $notBudgeted, "not budgeted in {$month}");

            $income = [];
            foreach ($view->income as $row) {
                $income[$row['category']->label()] = ['expected' => $row['expected']->minor(), 'actual' => $row['received']->minor()];
            }
            $this->assertSame($figures['income'], $income, "money in expected in {$month}");

            $over = array_map(static fn (BudgetLine $l): string => $l->category->label(), $view->over());
            sort($over);
            $wantOver = $figures['over'];
            sort($wantOver);
            $this->assertSame($wantOver, $over, "over in {$month}");

            $this->assertSame(
                [$figures['needs_category_out'], $figures['total_budgeted'], $figures['total_available'], $figures['total_actual_budgeted'], $figures['total_left'], $figures['total_not_budgeted'], $figures['total_out']],
                [$view->needsCategoryOut->minor(), $view->totalBudgeted->minor(), $view->totalAvailable->minor(), $view->totalSpent->minor(), $view->totalLeft->minor(), Money::sum(array_column($view->notBudgeted, 'spent'))->minor(), $view->totalOut->minor()],
                "the totals of {$month}",
            );
        }

        // October, as the mockups show it.
        $october = $budget->month('2026-10');
        $this->assertSame(['$5,780.00', '$5,075.98', '$2,295.18', '$1,591.16'], [$october->totalBudgeted->format(), $october->totalSpent->format(), $october->totalLeft->format(), $october->totalCarriedIn()->format()]);

        // Envelope mode: To assign and every category's available amount, month by month.
        foreach ($expected['envelope'] as $month => $figures) {
            $view = $budget->envelope($month);
            $this->assertSame($figures['envelope'], $view->budgeted, "{$month} has envelopes");

            if (! $figures['envelope']) {
                continue;
            }

            $this->assertSame(
                [$figures['money_in'], $figures['needs_category_in'], $figures['to_assign_carried_in'], $figures['returned'], $figures['assigned'], $figures['to_assign']],
                [$view->moneyIn->minor(), $view->needsCategoryIn->minor(), $view->toAssignCarriedIn->minor(), $view->returned->minor(), $view->assigned->minor(), $view->toAssign->minor()],
                "To assign in {$month}",
            );

            $lines = [];
            foreach ($view->lines as $line) {
                $lines[$line['category']->label()] = ['carried_in' => $line['carriedIn']->minor(), 'assigned' => $line['assigned']->minor(), 'moved' => $line['moved']->minor(), 'actual' => $line['spent']->minor(), 'available' => $line['available']->minor()];
            }
            ksort($lines);
            $want = $figures['categories'];
            ksort($want);
            $this->assertSame($want, $lines, "the envelopes of {$month}");

            $overspent = array_map(static fn (array $l): string => $l['category']->label(), $view->overspent());
            sort($overspent);
            $this->assertSame($figures['overspent'], $overspent, "overspent in {$month}");
            $this->assertCount(count($figures['moves']), array_filter($view->moves, static fn ($move): bool => $move->from_category_id !== null), "moves in {$month}");
        }
        $this->assertSame('$2,300.60', $budget->envelope('2026-10')->toAssign->format());

        // Subscriptions: each one's cost a month and a year, and the totals.
        $recurring = app(RecurringService::class);
        $subscriptions = $recurring->subscriptions(self::TODAY);
        $items = [];
        foreach ($subscriptions['active'] as $row) {
            $item = $row['item'];
            $items[$item->name] = [
                'name' => $item->name,
                'rhythm' => $item->rhythm->value,
                'amount' => abs($item->amount_minor),
                'monthly' => $row['monthly']->minor(),
                'annual' => $row['annual']->minor(),
                'status' => $item->status,
                'next' => $item->next_date?->format('Y-m-d'),
                'price_rise' => $row['rise'] === null ? null : ['from' => $row['rise']['from']->minor(), 'to' => $row['rise']['to']->minor(), 'date' => $row['rise']['date']->format('Y-m-d')],
                'review' => $item->review,
                'not_seen_yet' => $row['not_seen_yet'],
            ];
        }
        foreach ($subscriptions['cancelled'] as $item) {
            $annual = abs($item->amount_minor) * $item->rhythm->perYear();
            $items[$item->name] = ['name' => $item->name, 'rhythm' => $item->rhythm->value, 'amount' => abs($item->amount_minor), 'monthly' => BudgetService::halfUp($annual, 12), 'annual' => $annual, 'status' => $item->status, 'next' => null, 'price_rise' => null, 'review' => $item->review, 'not_seen_yet' => false];
        }
        $want = array_column($expected['subscriptions']['items'], null, 'name');
        ksort($want);
        ksort($items);
        $this->assertSame($want, $items, 'the subscriptions');
        $this->assertSame([$expected['subscriptions']['yearly_total'], $expected['subscriptions']['monthly_total'], $expected['subscriptions']['count_active']], [$subscriptions['yearly']->minor(), $subscriptions['monthly']->minor(), count($subscriptions['active'])]);
        $this->assertSame(['$1,540.48', '$128.37'], [$subscriptions['yearly']->format(), $subscriptions['monthly']->format()]);

        // October's bill calendar.
        $calendar = array_map(static fn (array $c): array => [
            'date' => $c['date']->format('Y-m-d'),
            'name' => $c['item']->name,
            'kind' => $c['item']->kind,
            'transfer' => $c['item']->isTransfer(),
            'expected' => $c['item']->amount_minor,
            'about' => $c['item']->about,
            'status' => $c['status'],
            'paid' => $c['paid'] === null ? null : ['date' => $c['paid']->date->format('Y-m-d'), 'amount' => $c['paid']->amount_minor],
        ], $recurring->calendar('2026-10-01', '2026-10-31', self::TODAY));
        $this->assertSame($expected['calendar_october'], $calendar, 'October\'s bill calendar');

        // The next 30 days.
        $coming = $recurring->coming(self::TODAY);
        $this->assertSame($expected['next_30_days']['items'], array_map(static fn (array $c): array => [
            'date' => $c['date']->format('Y-m-d'),
            'name' => $c['item']->name,
            'amount' => $c['item']->amount_minor,
            'about' => $c['item']->about,
            'transfer' => $c['item']->isTransfer(),
        ], $coming['items']));
        $this->assertSame([$expected['next_30_days']['out'], $expected['next_30_days']['in'], $expected['next_30_days']['transfers_out']], [$coming['out']->minor(), $coming['in']->minor(), $coming['transfers']->minor()]);

        // Home's summary (KEEP_0.2_PLAN.md, item 6).
        $home = $expected['home'];
        $this->assertSame(
            [$home['budget']['budgeted'], $home['budget']['spent_in_budgeted'], $home['budget']['spent_all'], $home['budget']['left']],
            [$october->totalBudgeted->minor(), $october->totalSpent->minor(), $october->totalOut->minor(), $october->totalLeft->minor()],
        );
        $this->assertSame($home['budget']['over'], array_map(static fn (BudgetLine $l): array => ['category' => $l->category->label(), 'over_by' => $l->left->negated()->minor()], $october->over()));
        $week = array_values(array_filter($recurring->coming(self::TODAY, 7)['items'], static fn (array $c): bool => $c['item']->amount_minor < 0));
        $this->assertSame($home['bills_next_7_days'], array_map(static fn (array $c): array => ['date' => $c['date']->format('Y-m-d'), 'name' => $c['item']->name, 'amount' => $c['item']->amount_minor, 'about' => $c['item']->about, 'transfer' => $c['item']->isTransfer()], $week));
        $this->assertSame(array_column($home['not_seen_yet'], 'name'), array_column(array_values(array_filter($calendar, static fn (array $c): bool => $c['status'] === 'not seen yet')), 'name'));

        // Every recurring item of year.json is in Keep, the confirmed ones from detection's proposals.
        $this->assertSame(count($this->year['recurring']), RecurringItem::query()->count());
        $this->assertSame(['Interest Paid|in'], array_map(static fn (Proposal $p): string => $p->key(), $recurring->proposals(self::TODAY)), 'what is left to confirm');
    }

    /** @return array<string, int|bool> */
    private function budgetLine(BudgetLine $line): array
    {
        return [
            'budgeted' => $line->budgeted->minor(),
            'rollover' => $line->rollover,
            'carried_in' => $line->carriedIn->minor(),
            'available' => $line->available->minor(),
            'actual' => $line->spent->minor(),
            'left' => $line->left->minor(),
            'carried_out' => $line->carriedOut()->minor(),
        ];
    }

    /**
     * @param  array<string, int>  $categories
     * @return array<string, int>
     */
    private function linesOf(array $categories, int $needs): array
    {
        if ($needs !== 0) {
            $categories['Needs a category'] = $needs;
        }
        ksort($categories);

        return $categories;
    }

    /**
     * @param  list<CategoryTotal>  $totals
     * @return array<string, int>
     */
    private function linesFrom(array $totals): array
    {
        $lines = [];
        foreach ($totals as $total) {
            $lines[$total->label()] = $total->amount->minor();
        }
        ksort($lines);

        return $lines;
    }
}
