<?php

namespace Tests\Support;

use App\Categories\CategoryService;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A generated household with ten years of history, for the timing test of
 * Keep 0.3's fix A.9 (plan decision W5). Test-only and made up: about 10,000
 * transactions over three accounts, a budget set from the first month with
 * three categories rolling over, and monthly bills that detection finds.
 *
 * It is written straight into the tables (no history, no rules), because it
 * is about how long the pages take, not about how the rows got there. The
 * numbers come from a fixed sequence, so every run builds the same household
 * for the same "today".
 */
final class TenYearHousehold
{
    /** @var array<string, int> account name => id */
    public array $accounts = [];

    /** @var array<string, int> "Group › Name" => category id */
    public array $categories = [];

    public int $transactions = 0;

    private int $seed = 20261113;

    public function __construct(private readonly CarbonImmutable $today) {}

    public function build(): self
    {
        app(CategoryService::class)->installStarterSet();

        foreach (Category::query()->with('group')->get() as $category) {
            $this->categories[$category->label()] = $category->id;
        }

        $last = Month::of($this->today);
        $first = Month::add($last, -119);
        $opening = Month::first($first)->subDay()->format('Y-m-d');
        $now = $this->today->format('Y-m-d H:i:s');

        foreach ([['Everyday checking', 'checking', 250000], ['Rainy day savings', 'savings', 1000000], ['Everyday card', 'credit', 0]] as [$name, $kind, $balance]) {
            $this->accounts[$name] = (int) DB::table('accounts')->insertGetId(['name' => $name, 'kind' => $kind, 'opening_balance_minor' => $balance, 'opening_date' => $opening, 'created_at' => $now, 'updated_at' => $now]);
        }

        $rows = [];
        $transfers = [];

        foreach (Month::range($first, $last) as $month) {
            $start = Month::first($month);
            $days = (int) $start->daysInMonth;
            $year = (int) substr($month, 0, 4) - (int) substr($first, 0, 4);
            $day = fn (int $d): string => $start->setDay(min($d, $days))->format('Y-m-d');
            $checking = $this->accounts['Everyday checking'];
            $card = $this->accounts['Everyday card'];

            $rows[] = [$checking, $day(1), 240000 + 5000 * $year, 'Brightline payroll', 'Income › Paycheck'];
            $rows[] = [$checking, $day(15), 240000 + 5000 * $year, 'Brightline payroll', 'Income › Paycheck'];
            $rows[] = [$checking, $day(1), -(140000 + 2500 * $year), 'Maple Court rent', 'Home › Rent or mortgage'];
            $rows[] = [$checking, $day(12), -$this->between(8000, 16000), 'City water and power', 'Bills › Utilities'];
            $rows[] = [$checking, $day(18), -6500, 'Fiberline internet', 'Bills › Internet'];
            $rows[] = [$card, $day(4), -1599, 'Streambox', 'Fun › Subscriptions'];
            $rows[] = [$card, $day(31), -999, 'Cloud locker', 'Fun › Subscriptions'];

            for ($k = 0; $k < 25; $k++) {
                $rows[] = [$card, $day($this->between(1, $days)), -$this->between(1200, 18000), ['Corner market', 'Green grocer', 'Bulk barn'][$k % 3], 'Food › Groceries'];
            }

            for ($k = 0; $k < 20; $k++) {
                $rows[] = [$card, $day($this->between(1, $days)), -$this->between(600, 6500), ['Noodle house', 'Corner cafe', 'Pizza place'][$k % 3], 'Food › Dining out'];
            }

            for ($k = 0; $k < 10; $k++) {
                $rows[] = [$card, $day($this->between(1, $days)), -$this->between(2500, 7000), 'Gas and go', 'Transportation › Fuel'];
            }

            for ($k = 0; $k < 14; $k++) {
                $rows[] = [$card, $day($this->between(1, $days)), -$this->between(500, 9000), 'Hardware barn', $k % 4 === 0 ? null : 'Shopping › Household'];
            }

            $rows[] = [$card, $day($this->between(1, $days)), $this->between(500, 3000), 'Hardware barn refund', 'Shopping › Household'];
            $transfers[] = [$checking, $card, $day(25), 150000];
            $transfers[] = [$checking, $this->accounts['Rainy day savings'], $day(16), 20000];
        }

        $insert = [];

        foreach ($rows as [$account, $date, $amount, $payee, $category]) {
            if ($date > $this->today->format('Y-m-d')) {
                continue;
            }

            $insert[] = [
                'account_id' => $account,
                'date' => $date,
                'amount_minor' => $amount,
                'payee' => $payee,
                'category_id' => $category === null ? null : $this->categories[$category],
                'source' => Transaction::TYPED,
                'payee_source' => Transaction::BY_YOU,
                'category_source' => $category === null ? null : Transaction::BY_YOU,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($insert, 400) as $chunk) {
            DB::table('transactions')->insert($chunk);
        }

        $this->transactions = count($insert);

        foreach ($transfers as [$from, $to, $date, $amount]) {
            if ($date > $this->today->format('Y-m-d')) {
                continue;
            }

            $out = (int) DB::table('transactions')->insertGetId(['account_id' => $from, 'date' => $date, 'amount_minor' => -$amount, 'payee' => 'Transfer', 'source' => Transaction::TYPED, 'payee_source' => Transaction::BY_YOU, 'created_at' => $now, 'updated_at' => $now]);
            $in = (int) DB::table('transactions')->insertGetId(['account_id' => $to, 'date' => $date, 'amount_minor' => $amount, 'payee' => 'Transfer', 'source' => Transaction::OTHER_SIDE, 'payee_source' => Transaction::BY_YOU, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('transactions')->where('id', $out)->update(['transfer_peer_id' => $in]);
            DB::table('transactions')->where('id', $in)->update(['transfer_peer_id' => $out]);
            $this->transactions += 2;
        }

        // A budget from the first month, raised each January, three categories rolling over.
        $budget = ['Food › Groceries' => 180000, 'Food › Dining out' => 60000, 'Transportation › Fuel' => 45000, 'Shopping › Household' => 40000, 'Bills › Utilities' => 13000, 'Bills › Internet' => 6500, 'Fun › Subscriptions' => 2600, 'Home › Rent or mortgage' => 150000];
        $amounts = [];

        foreach (Month::range($first, $last) as $month) {
            if ($month === $first || str_ends_with($month, '-01')) {
                $year = (int) substr($month, 0, 4) - (int) substr($first, 0, 4);

                foreach ($budget as $label => $cents) {
                    $amounts[] = ['month' => $month, 'category_id' => $this->categories[$label], 'amount_minor' => $cents + 2000 * $year, 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }

        DB::table('budget_amounts')->insert($amounts);

        foreach (['Food › Groceries', 'Food › Dining out', 'Shopping › Household'] as $label) {
            DB::table('budget_rollovers')->insert(['category_id' => $this->categories[$label], 'created_at' => $now, 'updated_at' => $now]);
        }

        return $this;
    }

    /** A number from a fixed sequence, from $low to $high. */
    private function between(int $low, int $high): int
    {
        $this->seed = ($this->seed * 1103515245 + 12345) % 2147483648;

        return $low + $this->seed % ($high - $low + 1);
    }
}
