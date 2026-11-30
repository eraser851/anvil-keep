<?php

namespace Tests\Unit\Plan\Debt;

use App\Money\Money;
use App\Plan\Debt\Interest;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\Minimum;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Terms;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * One month of interest and one minimum payment (Keep 0.4, plan decision
 * X10), against figures worked out by hand (mockups/keep-0.4/figures/
 * SPOT_CHECKS.md and the plan's own worked example):
 *
 * - interest is worked once per debt per month on the exact product and
 *   rounded half up to the cent: monthly = balance x APR / 1,200; daily =
 *   balance x APR / 36,500 x the days in that calendar month (365 every
 *   year); none = nothing;
 * - a month uses the promotional rate when its last day is on or before the
 *   promotion's last day;
 * - a percentage minimum is the percentage of the balance after that month's
 *   interest, half up; "plus interest" adds that month's interest; then the
 *   floor; never more than the balance owed.
 */
class InterestAndMinimumTest extends TestCase
{
    private static function visa(): Terms
    {
        return new Terms(aprMilli: 22990, method: InterestMethod::Daily, minimumRule: MinimumRule::Percent, minimumPercentMilli: 2000, minimumFloor: Money::ofMinor(3500), dueDay: 21);
    }

    private static function car(): Terms
    {
        return new Terms(aprMilli: 6490, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(38947), dueDay: 14);
    }

    private static function store(): Terms
    {
        return new Terms(aprMilli: 26990, method: InterestMethod::Daily, promoAprMilli: 0, promoUntil: '2027-03-31', rateCanChange: true, minimumRule: MinimumRule::PercentPlusInterest, minimumPercentMilli: 1000, minimumFloor: Money::ofMinor(3000), dueDay: 25);
    }

    public function test_the_plans_worked_example_monthly_and_daily(): void
    {
        // $14,872.19 at 6.49% monthly: 14,872.19 x 6.49 / 1,200 = 80.4337..., so $80.43.
        $car = Interest::forMonth(self::car(), Money::ofMinor(1487219), '2026-11');
        $this->assertSame(8043, $car->amount->minor());
        $this->assertSame(6490, $car->aprMilli);
        $this->assertFalse($car->promotional);

        // The Visa at 22.99% daily over a 30-day month: 1,284.57 x 22.99 / 36,500 x 30 = 24.2730..., so $24.27.
        $this->assertSame(2427, Interest::forMonth(self::visa(), Money::ofMinor(128457), '2026-11')->amount->minor());
        // December has 31 days: 1,273.84 x 22.99 x 31 / 36,500 = 24.8727... -> $24.87.
        $this->assertSame(2487, Interest::forMonth(self::visa(), Money::ofMinor(127384), '2026-12')->amount->minor());
        // The car in December: 14,563.15 x 6.49 / 1,200 = 78.76237 -> $78.76.
        $this->assertSame(7876, Interest::forMonth(self::car(), Money::ofMinor(1456315), '2026-12')->amount->minor());
        // The Mastercard in December, 85.59 x 27.49 x 31 / 36,500 = 1.99833 -> $2.00.
        $mastercard = new Terms(aprMilli: 27490, method: InterestMethod::Daily, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(4000), dueDay: 2);
        $this->assertSame(200, Interest::forMonth($mastercard, Money::ofMinor(8559), '2026-12')->amount->minor());
    }

    public function test_daily_interest_uses_365_days_and_the_months_own_days_in_a_leap_year(): void
    {
        // February 2028 has 29 days; the year is still divided by 365: 1,000.00 x 20.00 x 29 / 36,500 = 15.8904 -> $15.89.
        $terms = new Terms(aprMilli: 20000, method: InterestMethod::Daily, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(2500));
        $this->assertSame(1589, Interest::forMonth($terms, Money::ofMinor(100000), '2028-02')->amount->minor());
        // February 2027 has 28: 15.3424... -> $15.34.
        $this->assertSame(1534, Interest::forMonth($terms, Money::ofMinor(100000), '2027-02')->amount->minor());
    }

    public function test_interest_is_rounded_half_up(): void
    {
        // 1.00 x 6.000% / 1,200 = 0.005 exactly: half a cent rounds up to 1 cent.
        $terms = new Terms(aprMilli: 6000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100));
        $this->assertSame(1, Interest::forMonth($terms, Money::ofMinor(100), '2026-11')->amount->minor());
        // 0.99 x 6.000% / 1,200 = 0.00495: down to nothing.
        $this->assertSame(0, Interest::forMonth($terms, Money::ofMinor(99), '2026-11')->amount->minor());
    }

    public function test_an_interest_free_debt_has_no_interest(): void
    {
        $rosa = new Terms(aprMilli: 0, method: InterestMethod::None, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(10000), dueDay: 1);
        $interest = Interest::forMonth($rosa, Money::ofMinor(120000), '2026-11');

        $this->assertTrue($interest->amount->isZero());
        $this->assertSame(0, $interest->aprMilli);
        // "None" ignores any rate that was typed with it.
        $typed = new Terms(aprMilli: 5000, method: InterestMethod::None, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(10000));
        $this->assertTrue(Interest::forMonth($typed, Money::ofMinor(120000), '2026-11')->amount->isZero());
    }

    public function test_a_promotional_rate_applies_to_a_month_whose_last_day_is_on_or_before_its_end(): void
    {
        $store = self::store();

        // March 31 is the promotion's last day, so March is at 0%.
        $march = Interest::forMonth($store, Money::ofMinor(10759), '2027-03');
        $this->assertTrue($march->promotional);
        $this->assertSame(0, $march->aprMilli);
        $this->assertTrue($march->amount->isZero());

        // April is after it: 710.00 x 26.99 x 30 / 36,500 = 15.7503 -> $15.75.
        $april = Interest::forMonth($store, Money::ofMinor(71000), '2027-04');
        $this->assertFalse($april->promotional);
        $this->assertSame(26990, $april->aprMilli);
        $this->assertSame(1575, $april->amount->minor());

        // A promotion ending mid-month: the month's last day is after it, so the regular rate.
        $midMonth = new Terms(aprMilli: 26990, method: InterestMethod::Daily, promoAprMilli: 0, promoUntil: '2027-03-15', minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(3000));
        $this->assertFalse(Interest::forMonth($midMonth, Money::ofMinor(71000), '2027-03')->promotional);
        $this->assertTrue(Interest::forMonth($midMonth, Money::ofMinor(71000), '2027-02')->promotional);
    }

    public function test_minimums_by_hand(): void
    {
        // The Visa, November: 2% of $1,308.84 (after $24.27 interest) = 26.1768 -> 26.18, below the floor: $35.00.
        $this->assertSame(3500, Minimum::forMonth(self::visa(), Money::ofMinor(130884), Money::ofMinor(2427))->minor());
        // 2% of $2,000.00 = $40.00, above the floor.
        $this->assertSame(4000, Minimum::forMonth(self::visa(), Money::ofMinor(200000), Money::ofMinor(0))->minor());
        // 2% of $1,750.25 = 35.005 -> half up to $35.01.
        $this->assertSame(3501, Minimum::forMonth(self::visa(), Money::ofMinor(175025), Money::ofMinor(0))->minor());

        // The store card in April 2027: 1% of $725.75 = 7.2575 -> 7.26, plus $15.75 interest = 23.01, below the floor: $30.00.
        $this->assertSame(3000, Minimum::forMonth(self::store(), Money::ofMinor(72575), Money::ofMinor(1575))->minor());
        // The sheet's case, April 2027: 1% of $2,146.59 = 21.4659 -> 21.47, plus $46.59 = $68.06.
        $this->assertSame(6806, Minimum::forMonth(self::store(), Money::ofMinor(214659), Money::ofMinor(4659))->minor());

        // Fixed: the amount typed.
        $this->assertSame(38947, Minimum::forMonth(self::car(), Money::ofMinor(1495262), Money::ofMinor(8043))->minor());
    }

    public function test_a_minimum_is_never_more_than_the_balance_owed(): void
    {
        $this->assertSame(10000, Minimum::forMonth(self::car(), Money::ofMinor(10000), Money::ofMinor(54))->minor());
        // The floor too: $12.34 owed after interest pays $12.34, not $35.00.
        $this->assertSame(1234, Minimum::forMonth(self::visa(), Money::ofMinor(1234), Money::ofMinor(20))->minor());
    }

    public function test_terms_that_cannot_be_worked_are_refused(): void
    {
        $refused = 0;
        $cases = [
            fn () => new Terms(aprMilli: -1, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(-1)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Percent, minimumFloor: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Percent, minimumPercentMilli: 1000),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, promoAprMilli: 0, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, promoUntil: '2027-03-31', minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, promoAprMilli: 0, promoUntil: '2027-02-30', minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100)),
            fn () => new Terms(aprMilli: 1000, method: InterestMethod::Monthly, minimumRule: MinimumRule::Fixed, minimumAmount: Money::ofMinor(100), dueDay: 32),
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
