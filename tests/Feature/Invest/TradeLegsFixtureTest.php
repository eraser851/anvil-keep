<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Balances\Lines;
use App\Budget\BudgetService;
use App\Invest\CashLegs;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\Month;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5's trade legs (plan step 7, decision Y16) on the whole household:
 * the year, its 0.2 parts and the 0.4 extension built through Keep's
 * services (tests/Support/BuildsThePlan), then every activity of the
 * investment fixture added through Keep's own path (App\Invest\
 * ActivityService: the activity, its lots worked out again, its cash).
 * Checked against HouseholdInvest/expected.json, worked out without Keep's
 * code:
 *
 * - every cash row the activities make, with its day, amount, what it says,
 *   its category and whether it is a trade leg;
 * - each investment account's cash at every month end, the HSA's with its
 *   year;
 * - the lots and sale pieces, stored;
 * - what 0.5 adds to each month's money in and out (dividends, interest, the
 *   stand-alone fee) and nothing else: the trade legs are left out of every
 *   month's sums, and October's spending, money in and the budget are the
 *   0.2 figures to the cent;
 * - no trade leg needs a category, and the marks and the activities agree.
 *
 * The four new accounts are added through Keep's own path with their kinds
 * (brokerage, retirement, crypto exchange, crypto wallet) and their
 * tax-advantaged ticks, and the household's HSA, an "Other" account with a
 * year of rows, is changed to the retirement kind with its tick on, as the
 * fixture's changed_accounts says (plan step 8); its rows stay. The year is
 * built once per test, so the checks share one test.
 */
class TradeLegsFixtureTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    public function test_the_activitys_cash_and_lots_on_top_of_the_household_are_the_fixtures(): void
    {
        $this->buildThePlan();
        $expected = InvestFixture::expected();
        $invest = InvestFixture::invest();
        $balances = app(Balances::class);
        $lines = app(Lines::class);
        $months = $invest['months'];

        $before = $lines->byMonth($months[0], end($months));
        $needCategoryBefore = $balances->needCategory();

        // The four new accounts, opened on October 31, 2025 with their cash, of their own kinds; the HSA is the household's own.
        $accounts = ['hsa' => $this->accounts['hsa']->id];
        foreach ($invest['new_accounts'] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        // The HSA becomes a retirement-kind account before its first fund buy, its tick on; its year of rows stays.
        $hsaRows = Transaction::query()->where('account_id', $accounts['hsa'])->count();
        foreach ($invest['changed_accounts'] as $a) {
            $this->assertSame($a['kind_from'], $this->accounts[$a['key']]->kind->value);
            app(AccountService::class)->update($this->accounts[$a['key']]->refresh(), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
        }
        $kinds = [];
        $ticks = [];
        foreach (InvestFixture::taxAdvantaged() as $key => $tick) {
            $kinds[$key] = Account::query()->findOrFail($accounts[$key])->kind;
            $ticks[$key] = Account::query()->findOrFail($accounts[$key])->tax_advantaged;
        }
        $this->assertSame(['brk' => AccountKind::Brokerage, 'ira' => AccountKind::Retirement, 'exch' => AccountKind::CryptoExchange, 'wal' => AccountKind::CryptoWallet, 'hsa' => AccountKind::Retirement], $kinds);
        $this->assertSame(InvestFixture::taxAdvantaged(), $ticks);
        $this->assertSame($hsaRows, Transaction::query()->where('account_id', $accounts['hsa'])->count());
        $ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];
        $activities = InvestFixture::addThroughKeep($ids);
        $key = array_flip($activities);
        $accountKey = array_flip($accounts);

        // Every cash row, as expected.json lists them by account.
        $rows = Transaction::query()->with('category.group')
            ->where(fn ($q) => $q->whereNotNull('investment_activity_id')->orWhereIn('id', DB::table('investment_activities')->whereNotNull('transaction_id')->pluck('transaction_id')->all()))
            ->orderBy('date')->orderBy('id')->get();
        $own = DB::table('investment_activities')->whereNotNull('transaction_id')->pluck('id', 'transaction_id')->all();
        $found = [];
        foreach ($rows as $row) {
            $found[$accountKey[$row->account_id]][] = [
                'date' => $row->date->format('Y-m-d'),
                'amount' => $row->amount_minor,
                'what' => $row->payee,
                'trade_leg' => $row->isTradeLeg(),
                'category' => $row->category?->label(),
                'activity' => $key[$row->investment_activity_id ?? $own[$row->id]],
            ];
        }
        // expected.json says what each row is in lower case ("buy QRTZ"); the row's payee starts with a capital, as the approved mockups show it.
        $wanted = array_map(static fn (array $list): array => array_map(static fn (array $r): array => array_replace($r, ['what' => ucfirst($r['what'])]), $list), $expected['cash']);
        foreach ([&$found, &$wanted] as &$side) {
            ksort($side);
            foreach ($side as &$list) {
                usort($list, static fn (array $x, array $y): int => [$x['date'], $x['activity'], -$x['amount']] <=> [$y['date'], $y['activity'], -$y['amount']]);
            }
            unset($list);
        }
        unset($side);
        $this->assertSame($wanted, $found);
        $this->assertSame(26, $rows->count());
        $this->assertSame(20, $rows->filter(fn (Transaction $t): bool => $t->isTradeLeg())->count());

        // Each account's cash at every month end.
        foreach ($expected['month_ends'] as $end) {
            foreach ($end['accounts'] as $account => $figures) {
                $this->assertSame($figures['cash'], $balances->on(Account::query()->findOrFail($accounts[$account]), $end['date'])?->minor(), "{$account} cash on {$end['date']}");
            }
        }

        // The lots and sale pieces, stored.
        $this->assertSame($expected['counts']['lots_made'], DB::table('lots')->count());
        $open = [];
        $security = array_flip($ids['securities']);
        foreach (DB::table('lots')->orderBy('acquired_on')->orderBy('id')->get() as $lot) {
            if (preg_match('/^0\.?0*$/', (string) $lot->quantity_open) === 1) {
                continue;
            }
            $open[$accountKey[(int) $lot->account_id].'|'.$security[(int) $lot->security_id]][] = [
                'origin' => $key[(int) $lot->origin_activity_id],
                'acquired' => substr((string) $lot->acquired_on, 0, 10),
                'quantity_open' => (string) $lot->quantity_open,
                'basis_open' => $lot->basis_open_minor === null ? null : (int) $lot->basis_open_minor,
            ];
        }
        $wantedLots = array_filter($expected['lots_at_end']);
        ksort($wantedLots);
        ksort($open);
        $this->assertSame($wantedLots, $open);
        $pieces = DB::table('sale_pieces')->orderBy('id')->get()->map(static fn (object $p): array => [
            $key[(int) $p->sale_activity_id], $key[(int) $p->origin_activity_id], (string) $p->quantity, (int) $p->proceeds_minor,
            $p->basis_minor === null ? null : (int) $p->basis_minor, substr((string) $p->acquired_on, 0, 10), substr((string) $p->sold_on, 0, 10), (string) $p->term,
        ])->all();
        $this->assertSame(array_map(static fn (array $p): array => [$p['sale'], $p['origin'], $p['quantity'], $p['proceeds'], $p['basis'], $p['acquired'], $p['sold'], $p['term']], $expected['sale_pieces']), $pieces);

        // Each month: only the dividends, the interest and the fee are added; the trade legs are left out.
        $after = $lines->byMonth($months[0], end($months));
        $labels = Category::query()->with('group')->get()->mapWithKeys(fn (Category $c): array => [$c->id => $c->label()])->all();
        foreach ($months as $month) {
            $in = [];
            $out = [];
            foreach ($after[$month]->byCategory + $before[$month]->byCategory as $id => $unused) {
                $added = $after[$month]->of($id)->minus($before[$month]->of($id))->minor();
                if ($added > 0) {
                    $in[$labels[$id]] = $added;
                } elseif ($added < 0) {
                    $out[$labels[$id]] = -$added;
                }
            }
            $this->assertEquals($expected['income_and_spending_by_month'][$month]['money_in_added'], $in, "money in added in {$month}");
            $this->assertEquals($expected['income_and_spending_by_month'][$month]['money_out_added'], $out, "money out added in {$month}");
            $this->assertTrue($after[$month]->uncategorizedIn->equals($before[$month]->uncategorizedIn), "uncategorized money in in {$month}");
            $this->assertTrue($after[$month]->uncategorizedOut->equals($before[$month]->uncategorizedOut), "uncategorized money out in {$month}");

            $legs = (int) Transaction::query()->whereNotNull('investment_activity_id')->whereBetween('date', [Month::first($month)->format('Y-m-d'), Month::last($month)->format('Y-m-d')])->sum('amount_minor');
            $this->assertSame($expected['income_and_spending_by_month'][$month]['trade_legs_left_out'], $legs, "trade legs in {$month}");
        }

        // October: the 0.2 figures, unchanged by its two trade legs.
        $october = $expected['october_2026'];
        $spending = $balances->spendingMonth(2026, 10);
        $budget = app(BudgetService::class)->month('2026-10');
        $this->assertSame([$october['total_out'], $october['total_in']], [$spending->totalOut->minor(), $spending->totalIn->minor()]);
        $this->assertSame([$october['budget_spent_all'], $october['budget_spent_in_budgeted'], $october['budget_left']], [$budget->totalOut->minor(), $budget->totalSpent->minor(), $budget->totalLeft->minor()]);
        $this->assertSame('$5,152.23', $spending->totalOut->format());
        $legs = Money::ofMinor(array_sum(array_column($october['trade_legs_left_out'], 'amount')));
        $this->assertSame($october['if_legs_counted_total_out'], $spending->totalOut->minus($legs)->minor());

        // No trade leg needs a category, and every mark agrees with its activity.
        $this->assertSame($needCategoryBefore, $balances->needCategory());
        $this->assertSame([], app(CashLegs::class)->problems());

        // On screen (plan step 8, mockup YM46): the fixture's year in Harborview Brokerage, oldest first, each row
        // with the symbol on its date (LNTN before its symbol change, LNMG after), the cash and the pieces.
        $this->assertSame(['LNMG', 'Lantern Mills Group'], array_values((array) DB::table('securities')->where('id', $ids['securities']['LNTN'])->first(['symbol', 'name'])), 'the symbol change renamed it');
        $this->get(route('plan.investments.activity', ['account' => $accounts['brk']]))->assertOk()
            ->assertSeeInOrder(['Buy', 'HLI', '−$1,028.45', 'Sell', 'QRTZ', '+$279.55', 'Fee', 'Bills › Interest and fees: spending', 'Sell', 'OBCO', '1 piece: long basis missing',
                'Sell', 'QRTZ', '+$1,170.05', '2 pieces: long +$43.70, short +$93.15; chosen lots', 'Symbol change', 'LNTN', 'LNTN becomes LNMG, Lantern Mills Group: lots untouched',
                'Sell', 'HLI', '+$3,524.55', '2 pieces: long +$538.13, short +$14.01'], false);
    }
}
