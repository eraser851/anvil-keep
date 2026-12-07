<?php

namespace Tests\Support;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Models\RecurringItem;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\Debt\Debt;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\StatementBalance;
use App\Plan\Debt\Terms;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Keep 0.4's fixture extension (KEEP_0.4_PLAN.md, "Fixture additions",
 * decision X14), built on top of the Moreno household's year, for 0.4's
 * tests only: nothing here changes a 0.2 or 0.3 figure (the two new debts
 * open on October 1, 2026 with an opening balance and no transaction).
 *
 * The data is HouseholdPlan/plan.json; what it must add up to is in
 * HouseholdPlan/expected.json, worked out without Keep's code by
 * HouseholdPlan/expectations.php.
 *
 * addThePlan() writes the extension into Keep 0.4's tables: the two new
 * debts, the five debts' terms, the goals and their entries (each linked
 * entry to that day's transfer into Joint Savings), the essential categories,
 * the cushions and Wallet cash's warning, the two recurring transfers added
 * by hand, Riverside Piano Studio's end date, Spotify's skipped November 8,
 * the one-time Car registration, and the tracked plan (snowball from
 * September 30, its start balances from Keep's own ledger).
 * addTheThirteenthMonth() adds the rows of October 25 to November 30 that
 * touch the debt accounts and the statement's balance on the car loan, for
 * the tracking tests only (plan step 9). The three attachments are added by
 * the step that uses them (plan step 10).
 */
trait BuildsThePlan
{
    use BuildsTheYear;

    /** @var array<string, mixed> plan.json */
    protected array $planData = [];

    /** @return array<string, mixed> */
    protected function planJson(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPlan/plan.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function planExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPlan/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The year, its 0.2 parts, and the 0.4 extension. */
    protected function buildThePlan(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();
        $this->addThePlan();
    }

    protected function addThePlan(): void
    {
        $this->planData = $plan = $this->planJson();
        $this->at('2026-10-24 13:10');
        $now = '2026-10-24 13:10:00';

        // The two new debts, opened on October 1 with an opening balance and no transaction.
        foreach ($plan['new_accounts'] as $a) {
            $this->accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening']), $a['opened'], $a['institution']);
        }

        // The five debts' terms.
        foreach ($plan['debt_terms'] as $key => $t) {
            DB::table('debt_terms')->insert(['account_id' => $this->accounts[$key]->id, ...self::termColumns($t), 'created_at' => $now, 'updated_at' => $now]);
        }

        // The essential categories (the suggested set).
        foreach ($plan['essential_categories'] as $label) {
            DB::table('categories')->where('id', $this->category($label)->id)->update(['essential' => true]);
        }

        // The goals and their entries (the thirteenth month's entry waits for that month).
        foreach ($plan['goals'] as $position => $g) {
            $goal = DB::table('goals')->insertGetId([
                'name' => $g['name'],
                'target_minor' => $g['target'] ?? null,
                'target_months' => $g['target_months'] ?? null,
                'target_date' => $g['target_date'] ?? null,
                'money' => $g['money'],
                'account_id' => $g['account'] !== null ? $this->accounts[$g['account']]->id : null,
                'is_emergency' => $g['is_emergency'] ?? false,
                'starts_on' => $g['starts_on'],
                'status' => 'active',
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($g['entries'] as $e) {
                DB::table('goal_entries')->insert([
                    'goal_id' => $goal,
                    'date' => $e['date'],
                    'amount_minor' => $e['amount'],
                    'memo' => $e['memo'],
                    'transaction_id' => isset($e['transfer']) ? $this->transferInto($e['transfer'])->id : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Cash flow: checking and Wallet cash are in by their kind (in_cash_flow stays empty);
        // the cushions; Wallet cash's warning switched on.
        $cf = $plan['cash_flow'];
        foreach ($cf['cushions'] as $key => $cents) {
            DB::table('accounts')->where('id', $this->accounts[$key]->id)->update(['cushion_minor' => $cents]);
        }
        foreach ($cf['warning_on'] as $key) {
            DB::table('accounts')->where('id', $this->accounts[$key]->id)->update(['low_balance_warning' => true]);
        }

        // The two recurring transfers added by hand, the end date, the skipped occurrence.
        $recurring = app(RecurringService::class);
        foreach ($cf['new_recurring'] as $r) {
            $recurring->add([
                'name' => $r['name'],
                'kind' => $r['kind'],
                'payee' => $r['payee'],
                'account_id' => $this->accounts[$r['account']]->id,
                'category_id' => $this->category($r['category'])?->id,
                'transfer_account_id' => $this->accounts[$r['transfer_to']]->id,
                'rhythm' => Rhythm::from($r['rhythm']),
                'amount' => Money::ofMinor($r['amount']),
                'about' => $r['about'],
                'next_date' => $r['next'],
            ]);
        }
        foreach ($cf['ends_on'] as $name => $day) {
            DB::table('recurring_items')->where('id', $this->recurringItem($name)->id)->update(['ends_on' => $day]);
        }
        foreach ($cf['skipped'] as $s) {
            $item = $this->recurringItem($s['item']);
            $row = DB::table('recurring_occurrences')->where('recurring_item_id', $item->id)->where('due_date', $s['date']);
            if ($row->exists()) {
                $row->update(['skipped_at' => $now]);
            } else {
                DB::table('recurring_occurrences')->insert(['recurring_item_id' => $item->id, 'due_date' => $s['date'], 'transaction_id' => null, 'skipped_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // The one-time expected items.
        foreach ($cf['one_time'] as $o) {
            DB::table('planned_items')->insert(['date' => $o['date'], 'account_id' => $this->accounts[$o['account']]->id, 'amount_minor' => $o['amount'], 'name' => $o['name'], 'category_id' => $this->category($o['category'] ?? null)?->id, 'transfer_account_id' => null, 'transaction_id' => null, 'created_at' => $now, 'updated_at' => $now]);
        }

        // The tracked plan: snowball from September 30, the three debts of then, $100.00 extra.
        // Its start balances are Keep's own for September 30; its monthly amount is the
        // independent script's (the schedule's month 1 minimums plus the extra).
        $tp = $plan['tracked_plan'];
        $expected = $this->planExpected()['tracking']['plan'];
        $planId = DB::table('debt_plans')->insertGetId(['name' => 'Snowball from September 30, 2026', 'strategy' => $tp['order'], 'extra_minor' => $tp['extra'], 'budget_minor' => $expected['budget'], 'starts_on' => $tp['start'], 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($expected['order'] as $position => $key) {
            $owed = app(Balances::class)->on($this->accounts[$key], $tp['start'])?->negated()->minor() ?? throw new RuntimeException("{$key} was not open on {$tp['start']}.");
            DB::table('debt_plan_debts')->insert(['debt_plan_id' => $planId, 'account_id' => $this->accounts[$key]->id, 'position' => $position + 1, 'start_balance_minor' => $owed, ...self::termColumns($plan['debt_terms'][$key]), 'created_at' => $now, 'updated_at' => $now]);
        }

        $this->at('2026-10-24 13:20');
    }

    /**
     * The thirteenth month (October 25 to November 30, 2026), for the tracking
     * tests only (plan step 9): the rows that touch the debt accounts and the
     * transfers (both sides), typed through Keep's services, then, on
     * December 1, "Update to the statement's balance" on the car loan through
     * the helper itself, as the person signed in would.
     */
    protected function addTheThirteenthMonth(bool $withStatement = true): void
    {
        $m13 = $this->planData['thirteenth_month'] ?? $this->planJson()['thirteenth_month'];
        $this->at('2026-12-01 09:00');

        foreach ($m13['rows'] as $r) {
            app(TransactionService::class)->add($this->accounts[$r['account']], $r['date'], Money::ofMinor($r['amount']), $r['payee'], $this->category($r['category'])?->id);
        }

        foreach ($m13['transfers'] as $t) {
            app(TransferService::class)->add($this->accounts[$t['from']], $this->accounts[$t['to']], $t['date'], Money::ofMinor($t['amount']), $t['name']);
        }

        if ($withStatement) {
            $sb = $m13['statement_balance'];
            app(StatementBalance::class)->add($this->accounts[$sb['account']], Money::ofMinor(-$sb['lender_balance']), $sb['date']);
        }
    }

    /**
     * The debts as a schedule starts them: each account's balance owed at the
     * end of the day (Keep's own figure) and its stored terms.
     *
     * @param  list<string>  $keys
     * @return list<Debt>
     */
    protected function planDebts(array $keys, string $day): array
    {
        return array_map(function (string $key) use ($day): Debt {
            $account = $this->accounts[$key];
            $row = (array) DB::table('debt_terms')->where('account_id', $account->id)->first();

            return new Debt($key, $account->name, app(Balances::class)->on($account, $day)->negated(), self::termsFromRow($row));
        }, $keys);
    }

    /** Terms from a debt_terms (or debt_plan_debts) row. */
    protected static function termsFromRow(array $row): Terms
    {
        return new Terms(
            aprMilli: (int) $row['apr_milli'],
            method: InterestMethod::from($row['interest_method']),
            minimumRule: MinimumRule::from($row['minimum_rule']),
            promoAprMilli: $row['promo_apr_milli'] === null ? null : (int) $row['promo_apr_milli'],
            promoUntil: $row['promo_until'] === null ? null : substr((string) $row['promo_until'], 0, 10),
            rateCanChange: (bool) $row['rate_can_change'],
            minimumAmount: $row['minimum_minor'] === null ? null : Money::ofMinor((int) $row['minimum_minor']),
            minimumPercentMilli: $row['minimum_percent_milli'] === null ? null : (int) $row['minimum_percent_milli'],
            minimumFloor: $row['minimum_floor_minor'] === null ? null : Money::ofMinor((int) $row['minimum_floor_minor']),
            dueDay: $row['due_day'] === null ? null : (int) $row['due_day'],
        );
    }

    /** plan.json's terms as debt_terms' columns. */
    private static function termColumns(array $t): array
    {
        $min = $t['minimum'];

        return [
            'apr_milli' => $t['apr_milli'],
            'interest_method' => $t['method'],
            'promo_apr_milli' => $t['promo_apr_milli'],
            'promo_until' => $t['promo_until'],
            'rate_can_change' => $t['can_change'],
            'minimum_rule' => $min['rule'],
            'minimum_minor' => $min['amount'] ?? null,
            'minimum_percent_milli' => $min['percent_milli'] ?? null,
            'minimum_floor_minor' => $min['floor'] ?? null,
            'due_day' => $t['due_day'],
        ];
    }

    /** "2026-06-04 chk->sav 400.00": the side of that transfer in the account it went to. */
    private function transferInto(string $what): Transaction
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\w+)->(\w+) ([\d,]+)\.(\d{2})$/', $what, $m) !== 1) {
            throw new RuntimeException("Not a transfer: {$what}");
        }

        return Transaction::query()
            ->where('account_id', $this->accounts[$m[3]]->id)
            ->where('date', $m[1])
            ->where('amount_minor', (int) (str_replace(',', '', $m[4]).$m[5]))
            ->whereNotNull('transfer_peer_id')
            ->firstOrFail();
    }

    private function recurringItem(string $name): RecurringItem
    {
        return RecurringItem::query()->where('name', $name)->firstOrFail();
    }
}
