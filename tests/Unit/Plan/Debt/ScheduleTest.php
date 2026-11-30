<?php

namespace Tests\Unit\Plan\Debt;

use App\Money\Money;
use App\Plan\Debt\Debt;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Order;
use App\Plan\Debt\Schedule;
use App\Plan\Debt\ScheduleMonth;
use App\Plan\Debt\Terms;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The debt planner's schedules (Keep 0.4, plan decisions X10 to X12), month
 * by month and debt by debt to the cent, against the fixture extension's
 * expected figures (tests/Support/HouseholdPlan/expected.json, worked out by
 * HouseholdPlan/expectations.php without Keep's code, and before it by the
 * mockups' independent script with three months of each schedule worked by
 * hand). The hand-worked figures are also written out here.
 *
 * The five debts on October 24, 2026 (owed): Everyday Cash Mastercard
 * $318.40, Oakline Home store card $860.00, Loan from Aunt Rosa $1,200.00,
 * Travel Rewards Visa $1,284.57, Car loan $14,872.19; their terms are
 * HouseholdPlan/plan.json's. Month 1 is November 2026; the monthly amount is
 * month 1's minimums, $594.47, plus $200.00 extra.
 */
class ScheduleTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $plan = [];

    /** @var array<string, mixed> */
    private static array $expected = [];

    /** @var array<string, int> the debts' balances owed at the end of October 24, 2026 */
    private const OWED = ['visa' => 128457, 'mc' => 31840, 'car' => 1487219, 'rosa' => 120000, 'store' => 86000];

    private const NAMES = ['visa' => 'Travel Rewards Visa', 'mc' => 'Everyday Cash Mastercard', 'car' => 'Car loan', 'rosa' => 'Loan from Aunt Rosa', 'store' => 'Oakline Home store card'];

    public static function setUpBeforeClass(): void
    {
        $here = dirname(__DIR__, 3).'/Support/HouseholdPlan/';
        self::$plan = json_decode((string) file_get_contents($here.'plan.json'), true, 512, JSON_THROW_ON_ERROR);
        self::$expected = json_decode((string) file_get_contents($here.'expected.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** plan.json's terms as Keep's. */
    public static function terms(array $t, ?array $minimum = null): Terms
    {
        $min = $minimum ?? $t['minimum'];

        return new Terms(
            aprMilli: $t['apr_milli'],
            method: InterestMethod::from($t['method']),
            promoAprMilli: $t['promo_apr_milli'],
            promoUntil: $t['promo_until'],
            rateCanChange: $t['can_change'],
            minimumRule: MinimumRule::from($min['rule']),
            minimumAmount: isset($min['amount']) ? Money::ofMinor($min['amount']) : null,
            minimumPercentMilli: $min['percent_milli'] ?? null,
            minimumFloor: isset($min['floor']) ? Money::ofMinor($min['floor']) : null,
            dueDay: $t['due_day'],
        );
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, int>  $owed
     * @return list<Debt>
     */
    private function debts(array $keys, array $owed = self::OWED, array $minimums = []): array
    {
        return array_map(fn (string $k): Debt => new Debt($k, self::NAMES[$k], Money::ofMinor($owed[$k]), self::terms(self::$plan['debt_terms'][$k], $minimums[$k] ?? null)), $keys);
    }

    /** A schedule as expected.json writes one, to compare value by value. */
    private function shape(Schedule $s): array
    {
        $months = array_map(static function (ScheduleMonth $m): array {
            $debts = [];
            foreach ($m->lines as $key => $line) {
                $debts[$key] = ['carried_in' => $line->carriedIn->minor(), 'interest' => $line->interest->minor(), 'apr' => $line->aprMilli, 'promo' => $line->promotional, 'minimum' => $line->minimum->minor(), 'payment' => $line->payment->minor(), 'after' => $line->after->minor()];
            }

            return ['month' => $m->month, 'debts' => $debts, 'interest' => $m->interest->minor(), 'payment' => $m->payment->minor(), 'owed_after' => $m->owedAfter->minor(), 'budget' => $m->budget->minor(), 'minimums' => $m->minimums->minor(), 'unspent' => $m->unspent->minor(), 'over_by' => $m->overBy->minor()];
        }, $s->months);

        return [
            'order' => $s->order(), 'budget' => $s->budget->minor(), 'months' => $months,
            'months_to_debt_free' => $s->monthsToDebtFree(), 'debt_free_month' => $s->debtFreeMonth(),
            'total_interest' => $s->totalInterest->minor(), 'total_paid' => $s->totalPaid->minor(), 'payoff' => $s->payoff,
            'over_months' => array_map(static fn (ScheduleMonth $m): array => ['month' => $m->month, 'budget' => $m->budget->minor(), 'minimums' => $m->minimums->minor(), 'over_by' => $m->overBy->minor()], $s->markedMonths()),
            'never' => $s->neverEnds,
        ];
    }

    /** expected.json's schedule, without the working-out strings. */
    private function expectedShape(array $e): array
    {
        $months = array_map(static function (array $m): array {
            foreach ($m['debts'] as $k => $d) {
                unset($m['debts'][$k]['exact']);
            }

            return $m;
        }, $e['months']);

        return [
            'order' => $e['order'], 'budget' => $e['budget'], 'months' => $months,
            'months_to_debt_free' => $e['months_to_debt_free'], 'debt_free_month' => $e['debt_free_month'],
            'total_interest' => $e['total_interest'], 'total_paid' => $e['total_paid'], 'payoff' => $e['payoff'],
            'over_months' => $e['over_months'], 'never' => $e['stop'] !== null,
        ];
    }

    private function five(): array
    {
        return $this->debts(['visa', 'mc', 'car', 'rosa', 'store']);
    }

    // ---------------------------------------------------------------------
    // The fixture's four schedules, every month and debt

    public function test_snowball_month_by_month_26_months_and_1450_24_of_interest(): void
    {
        $s = Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['schedules']['snowball']), $this->shape($s));
        $this->assertSame(['mc', 'store', 'rosa', 'visa', 'car'], $s->order());
        $this->assertSame([79447, 26, '2028-12', 145024, 1998540], [$s->budget->minor(), $s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()]);
    }

    public function test_avalanche_month_by_month_26_months_and_1410_93_of_interest(): void
    {
        $s = Schedule::of($this->five(), Order::Avalanche, Money::ofMinor(20000), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['schedules']['avalanche']), $this->shape($s));
        $this->assertSame(['mc', 'store', 'visa', 'car', 'rosa'], $s->order());
        $this->assertSame([79447, 26, '2028-12', 141093, 1994609], [$s->budget->minor(), $s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()]);
    }

    public function test_the_custom_order_month_by_month_26_months_and_1502_24_of_interest(): void
    {
        // Your own order: Aunt Rosa, the Visa, the store card, the Mastercard, the car.
        $s = Schedule::of($this->debts(['rosa', 'visa', 'store', 'mc', 'car']), Order::Custom, Money::ofMinor(20000), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['schedules']['custom']), $this->shape($s));
        $this->assertSame([79447, 26, '2028-12', 150224, 2003740], [$s->budget->minor(), $s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()]);
    }

    public function test_minimums_only_month_by_month_65_months_and_3140_27_of_interest(): void
    {
        $s = Schedule::minimumsOnly($this->five(), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['schedules']['minimums']), $this->shape($s));
        $this->assertSame([65, '2032-03', 314027, 2167543], [$s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()]);
        $this->assertNull($s->order);
    }

    public function test_the_hand_worked_months(): void
    {
        $snowball = Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-24');
        $avalanche = Schedule::of($this->five(), Order::Avalanche, Money::ofMinor(20000), '2026-10-24');
        $custom = Schedule::of($this->debts(['rosa', 'visa', 'store', 'mc', 'car']), Order::Custom, Money::ofMinor(20000), '2026-10-24');
        $minimums = Schedule::minimumsOnly($this->five(), '2026-10-24');
        $cents = static fn (ScheduleMonth $m, string $k, string $field): int => $m->lines[$k]->{$field}->minor();

        // Month 1, November 2026: the same interest and minimums in every schedule.
        foreach ([$snowball, $avalanche, $custom, $minimums] as $s) {
            $nov = $s->months[0];
            $this->assertSame('2026-11', $nov->month);
            $this->assertSame([719, 0, 0, 2427, 8043], [$cents($nov, 'mc', 'interest'), $cents($nov, 'store', 'interest'), $cents($nov, 'rosa', 'interest'), $cents($nov, 'visa', 'interest'), $cents($nov, 'car', 'interest')]);
            $this->assertSame([4000, 3000, 10000, 3500, 38947], [$cents($nov, 'mc', 'minimum'), $cents($nov, 'store', 'minimum'), $cents($nov, 'rosa', 'minimum'), $cents($nov, 'visa', 'minimum'), $cents($nov, 'car', 'minimum')]);
            $this->assertSame(59447, $nov->minimums->minor());
            $this->assertSame([127384, 1456315], [$cents($nov, 'visa', 'after'), $cents($nov, 'car', 'after')]);
        }

        // Snowball, November: the $200.00 left goes to the Mastercard: paid $240.00, after $85.59; owed $17,852.58.
        $this->assertSame([24000, 8559], [$cents($snowball->months[0], 'mc', 'payment'), $cents($snowball->months[0], 'mc', 'after')]);
        $this->assertSame(1785258, $snowball->months[0]->owedAfter->minor());
        $this->assertSame(1785258, $avalanche->months[0]->owedAfter->minor());
        // Your own order: Aunt Rosa gets $300.00 (after $900.00); the Mastercard $40.00 (after $285.59).
        $this->assertSame([30000, 90000, 28559], [$cents($custom->months[0], 'rosa', 'payment'), $cents($custom->months[0], 'rosa', 'after'), $cents($custom->months[0], 'mc', 'after')]);
        $this->assertSame(1785258, $custom->months[0]->owedAfter->minor());
        $this->assertSame(1805258, $minimums->months[0]->owedAfter->minor());

        // December: the Mastercard is paid off ($87.59 after $2.00 interest) and the other $152.41 goes on to the store card the same month.
        $dec = $snowball->months[1];
        $this->assertSame([200, 8759, 0], [$cents($dec, 'mc', 'interest'), $cents($dec, 'mc', 'payment'), $cents($dec, 'mc', 'after')]);
        $this->assertSame([18241, 64759], [$cents($dec, 'store', 'payment'), $cents($dec, 'store', 'after')]);
        $this->assertSame([2487, 126371, 7876, 1425244], [$cents($dec, 'visa', 'interest'), $cents($dec, 'visa', 'after'), $cents($dec, 'car', 'interest'), $cents($dec, 'car', 'after')]);
        $this->assertSame(1716374, $dec->owedAfter->minor());
        $this->assertSame('2026-12', $snowball->payoff['mc']);
        $this->assertSame(1716841, $custom->months[1]->owedAfter->minor());
        $this->assertSame(1756841, $minimums->months[1]->owedAfter->minor());

        // January: the Mastercard's $40.00 is freed and stays in the amount, so the store card gets $270.00 (after $377.59).
        $jan = $snowball->months[2];
        $this->assertArrayNotHasKey('mc', $jan->lines);
        $this->assertSame(55447, $jan->minimums->minor());
        $this->assertSame(79447, $jan->budget->minor());
        $this->assertSame([27000, 37759], [$cents($jan, 'store', 'payment'), $cents($jan, 'store', 'after')]);
        $this->assertSame([2467, 125338, 7708, 1394005], [$cents($jan, 'visa', 'interest'), $cents($jan, 'visa', 'after'), $cents($jan, 'car', 'interest'), $cents($jan, 'car', 'after')]);
        $this->assertSame([589, 21815, 30000], [$cents($custom->months[2], 'mc', 'interest'), $cents($custom->months[2], 'mc', 'after'), $cents($custom->months[2], 'rosa', 'after')]);

        // March 2027, where snowball and avalanche part: the store card finishes and $162.41 flows on,
        // to Aunt Rosa in the snowball ($262.41, after $537.59) and to the Visa in the avalanche ($197.41, after $1,067.29).
        $this->assertSame(['2027-03', 0, 26241, 53759, 122970], [$snowball->months[4]->month, $cents($snowball->months[4], 'store', 'after'), $cents($snowball->months[4], 'rosa', 'payment'), $cents($snowball->months[4], 'rosa', 'after'), $cents($snowball->months[4], 'visa', 'after')]);
        $this->assertSame([2422, 19741, 106729, 70000], [$cents($avalanche->months[4], 'visa', 'interest'), $cents($avalanche->months[4], 'visa', 'payment'), $cents($avalanche->months[4], 'visa', 'after'), $cents($avalanche->months[4], 'rosa', 'after')]);
    }

    public function test_paid_less_interest_is_the_starting_balances_in_every_schedule(): void
    {
        foreach ([
            Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-24'),
            Schedule::of($this->five(), Order::Avalanche, Money::ofMinor(20000), '2026-10-24'),
            Schedule::of($this->debts(['rosa', 'visa', 'store', 'mc', 'car']), Order::Custom, Money::ofMinor(20000), '2026-10-24'),
            Schedule::minimumsOnly($this->five(), '2026-10-24'),
        ] as $s) {
            $this->assertSame(1853516, $s->totalPaid->minus($s->totalInterest)->minor());
        }
    }

    // ---------------------------------------------------------------------
    // The plan's edge cases that belong to the arithmetic

    public function test_an_interest_free_debt(): void
    {
        // Aunt Rosa alone: $1,200.00 at $100.00 a month, no extra: 12 months, no interest.
        $s = Schedule::of($this->debts(['rosa']), Order::Snowball, Money::zero(), '2026-10-24');

        $this->assertSame([12, '2027-10', 0, 120000], [$s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()]);
        foreach ($s->months as $month) {
            $this->assertTrue($month->interest->isZero());
        }
    }

    public function test_a_promotional_rate_ending_mid_plan_and_the_rate_that_can_change(): void
    {
        $s = Schedule::of($this->debts(['rosa', 'visa', 'store', 'mc', 'car']), Order::Custom, Money::ofMinor(20000), '2026-10-24');
        [$march, $april] = [$s->months[4], $s->months[5]];

        $this->assertSame(['2027-03', true, 0, 0], [$march->month, $march->lines['store']->promotional, $march->lines['store']->aprMilli, $march->lines['store']->interest->minor()]);
        // April: the store card carries $710.00 in, at the regular 26.99%: $15.75; its minimum $30.00; after $695.75.
        $this->assertSame(['2027-04', false, 26990, 71000, 1575, 3000, 69575], [$april->month, $april->lines['store']->promotional, $april->lines['store']->aprMilli, $april->lines['store']->carriedIn->minor(), $april->lines['store']->interest->minor(), $april->lines['store']->minimum->minor(), $april->lines['store']->after->minor()]);

        // The store card's rate is ticked "can change": the schedule keeps it as typed and names it.
        $this->assertSame(['store'], $s->rateCanChange());
        $this->assertSame(['store'], $s->promotional());
    }

    public function test_a_later_month_whose_minimums_are_above_the_fixed_amount_pays_them_and_is_marked(): void
    {
        // The sheet's case: the store card alone as if it owed $2,400.00, $30.00 extra. Month 1
        // (0%) has the $30.00 floor, so the fixed amount is $60.00; in April 2027 the minimum
        // (1% plus interest) is $68.06, $8.06 more, and is paid anyway.
        $s = Schedule::of($this->debts(['store'], ['store' => 240000]), Order::Snowball, Money::ofMinor(3000), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['alt']['minimums_over']), $this->shape($s));
        $this->assertSame(6000, $s->budget->minor());
        $first = $s->markedMonths()[0];
        $this->assertSame(['2027-04', 4659, 6806, 806, 6806, 207853], [$first->month, $first->interest->minor(), $first->minimums->minor(), $first->overBy->minor(), $first->payment->minor(), $first->owedAfter->minor()]);
        $this->assertTrue($first->isMarked());
        $this->assertCount(13, $s->markedMonths());
        // None of the fixture's four schedules has such a month.
        $this->assertSame([], Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-24')->markedMonths());
        $this->assertSame([], Schedule::minimumsOnly($this->five(), '2026-10-24')->markedMonths());
    }

    public function test_a_plan_that_never_ends_stops_after_12_months_without_the_total_falling(): void
    {
        // The Visa alone with its minimum typed as a fixed $20.00, less than a month's interest, and no extra.
        $s = Schedule::of($this->debts(['visa'], self::OWED, ['visa' => ['rule' => 'fixed', 'amount' => 2000]]), Order::Snowball, Money::zero(), '2026-10-24');

        $this->assertSame($this->expectedShape(self::$expected['alt']['never']), $this->shape($s));
        $this->assertTrue($s->neverEnds);
        $this->assertSame(Schedule::STOPPED_NOT_FALLING, $s->stopReason);
        $this->assertCount(12, $s->months);
        $this->assertNull($s->monthsToDebtFree());
        $this->assertNull($s->debtFreeMonth());
        // Each of the 12 months owes more at its end than the month before.
        $previous = 128457;
        foreach ($s->months as $month) {
            $this->assertGreaterThanOrEqual($previous, $month->owedAfter->minor());
            $previous = $month->owedAfter->minor();
        }
    }

    public function test_a_schedule_that_falls_too_slowly_stops_at_600_months(): void
    {
        // No interest, $10,000.00 owed, a minimum of one cent: it falls every month but would take a million.
        $terms = new Terms(aprMilli: 0, method: InterestMethod::None, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(1));
        $s = Schedule::of([new Debt('slow', 'Slow loan', Money::ofMinor(1000000), $terms)], Order::Snowball, Money::zero(), '2026-10-24');

        $this->assertTrue($s->neverEnds);
        $this->assertSame(Schedule::STOPPED_AT_LIMIT, $s->stopReason);
        $this->assertCount(Schedule::MAX_MONTHS, $s->months);
        $this->assertSame(1000000 - 600, $s->months[599]->owedAfter->minor());
    }

    public function test_a_payoff_month_whose_leftover_flows_on_and_the_last_months_unspent_amount(): void
    {
        // Two interest-free debts of $150.00 and $500.00, $100.00 minimums, $50.00 extra: $250.00 a month.
        $terms = new Terms(aprMilli: 0, method: InterestMethod::None, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(10000));
        $s = Schedule::of([new Debt('a', 'A', Money::ofMinor(15000), $terms), new Debt('b', 'B', Money::ofMinor(50000), $terms)], Order::Snowball, Money::ofMinor(5000), '2026-10-24');

        // November: A takes its $100.00 and $50.00 more, and is paid; B its $100.00.
        $this->assertSame([15000, 0, 10000, 40000], [$s->months[0]->lines['a']->payment->minor(), $s->months[0]->lines['a']->after->minor(), $s->months[0]->lines['b']->payment->minor(), $s->months[0]->lines['b']->after->minor()]);
        // December: A's $100.00 is freed and stays: B gets $250.00.
        $this->assertSame([25000, 15000], [$s->months[1]->lines['b']->payment->minor(), $s->months[1]->lines['b']->after->minor()]);
        // January: B owes $150.00, so $100.00 of the $250.00 is not needed.
        $this->assertSame([15000, 0, 10000], [$s->months[2]->lines['b']->payment->minor(), $s->months[2]->lines['b']->after->minor(), $s->months[2]->unspent->minor()]);
        $this->assertSame(['a' => '2026-11', 'b' => '2027-01'], $s->payoff);

        // Leftover within one month across debts: A owes $30.00 and is paid by its minimum, the rest goes to B the same month.
        $s = Schedule::of([new Debt('a', 'A', Money::ofMinor(3000), $terms), new Debt('b', 'B', Money::ofMinor(50000), $terms)], Order::Snowball, Money::ofMinor(5000), '2026-10-24');
        $this->assertSame([3000, 0, 15000, 18000], [$s->months[0]->lines['a']->minimum->minor(), $s->months[0]->unspent->minor(), $s->months[0]->lines['b']->payment->minor(), $s->budget->minor()]);
    }

    public function test_the_gap_between_the_start_date_and_month_1_is_not_scheduled(): void
    {
        // A plan started on October 24 and one started on October 1 or 31 with the same balances are the same: month 1 is November.
        $a = $this->shape(Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-24'));
        $this->assertSame($a, $this->shape(Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-01')));
        $this->assertSame($a, $this->shape(Schedule::of($this->five(), Order::Snowball, Money::ofMinor(20000), '2026-10-31')));

        // The tracked plan: started September 30 with that day's balances, so month 1 is October (31 days).
        $tracked = self::$expected['tracking']['plan'];
        $s = Schedule::of($this->debts(['visa', 'mc', 'car'], ['visa' => 57491, 'mc' => 25176, 'car' => 1526166]), Order::Snowball, Money::ofMinor(10000), '2026-09-30');
        $this->assertSame($this->expectedShape($tracked), $this->shape($s));
        $this->assertSame(['2026-10', 56447, 588, 1123, 8254], [$s->months[0]->month, $s->budget->minor(), $s->months[0]->lines['mc']->interest->minor(), $s->months[0]->lines['visa']->interest->minor(), $s->months[0]->lines['car']->interest->minor()]);
        $this->assertSame([14000, 11764, 55114, 1495473, 1464614], [$s->months[0]->lines['mc']->payment->minor(), $s->months[0]->lines['mc']->after->minor(), $s->months[0]->lines['visa']->after->minor(), $s->months[0]->lines['car']->after->minor(), $s->months[1]->lines['car']->after->minor()]);
    }

    public function test_the_orders_ties_and_a_fixed_order(): void
    {
        $monthly = static fn (int $apr): Terms => new Terms(aprMilli: $apr, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(2500));
        $debts = [
            new Debt('b', 'Bravo', Money::ofMinor(50000), $monthly(18000)),
            new Debt('a', 'Alpha', Money::ofMinor(50000), $monthly(18000)),
            new Debt('c', 'Charlie', Money::ofMinor(50000), $monthly(24000)),
            new Debt('d', 'Delta', Money::ofMinor(20000), $monthly(9000)),
        ];

        // Snowball: the smallest balance first; ties: the higher rate first, then the name.
        $this->assertSame(['d', 'c', 'a', 'b'], Schedule::of($debts, Order::Snowball, Money::zero(), '2026-10-24')->order());
        // Avalanche: the highest rate first; ties: the smaller balance first, then the name.
        $this->assertSame(['c', 'a', 'b', 'd'], Schedule::of($debts, Order::Avalanche, Money::zero(), '2026-10-24')->order());
        // Your own: as given.
        $this->assertSame(['b', 'a', 'c', 'd'], Schedule::of($debts, Order::Custom, Money::zero(), '2026-10-24')->order());

        // Avalanche uses the regular rate, after any promotion: the store card (0% now, 26.99% after March) comes before the Visa (22.99%).
        $this->assertSame(['mc', 'store', 'visa', 'car', 'rosa'], Schedule::of($this->five(), Order::Avalanche, Money::zero(), '2026-10-24')->order());
    }

    public function test_what_cannot_be_scheduled_is_refused(): void
    {
        $terms = new Terms(aprMilli: 0, method: InterestMethod::None, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100));
        $one = [new Debt('a', 'A', Money::ofMinor(1000), $terms)];
        $refused = 0;
        $cases = [
            fn () => Schedule::of([], Order::Snowball, Money::zero(), '2026-10-24'),
            fn () => Schedule::of($one, Order::Snowball, Money::ofMinor(-1), '2026-10-24'),
            fn () => Schedule::of($one, Order::Snowball, Money::zero(), '2026-13-01'),
            fn () => Schedule::of([...$one, ...$one], Order::Snowball, Money::zero(), '2026-10-24'),
            fn () => new Debt('z', 'Nothing owed', Money::zero(), $terms),
            fn () => new Debt('z', 'Money in', Money::ofMinor(-100), $terms),
        ];

        foreach ($cases as $case) {
            try {
                $case();
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(count($cases), $refused);
    }
}
