<?php

namespace App\Plan\Debt;

use App\Money\Money;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A debt's terms as typed once (Keep 0.4, plan section D; the debt_terms
 * table, and the copy each plan keeps in debt_plan_debts):
 *
 * - the annual percentage rate in whole thousandths of a percent (22.99% is
 *   22990), up to 999.999%;
 * - how interest is worked (InterestMethod);
 * - an optional promotional rate and the last day it applies (both or
 *   neither): a month whose last day is on or before that day uses it;
 * - "this rate can change": the schedule keeps the rate as typed and lists
 *   the debt as one whose rate is assumed constant;
 * - the minimum payment (MinimumRule): a fixed amount, or a percentage (in
 *   thousandths of a percent) with a floor;
 * - the due day, 1 to 31 (shown in the schedule; the arithmetic is monthly).
 */
final readonly class Terms
{
    /** The highest rate that can be typed: 999.999%. */
    public const MAX_APR_MILLI = 999999;

    public function __construct(
        public int $aprMilli,
        public InterestMethod $method,
        public MinimumRule $minimumRule,
        public ?int $promoAprMilli = null,
        public ?string $promoUntil = null,
        public bool $rateCanChange = false,
        public ?Money $minimumAmount = null,
        public ?int $minimumPercentMilli = null,
        public ?Money $minimumFloor = null,
        public ?int $dueDay = null,
    ) {
        self::checkRate($aprMilli, 'The rate');

        if (($promoAprMilli === null) !== ($promoUntil === null)) {
            throw new InvalidArgumentException('A promotional rate needs both its rate and its last day.');
        }

        if ($promoAprMilli !== null) {
            self::checkRate($promoAprMilli, 'The promotional rate');
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $promoUntil, new DateTimeZone('UTC'));
            if ($day === false || $day->format('Y-m-d') !== $promoUntil) {
                throw new InvalidArgumentException("The promotional rate's last day must be a date (YYYY-MM-DD).");
            }
        }

        if ($minimumRule === MinimumRule::Fixed) {
            if ($minimumAmount === null || $minimumAmount->isNegative()) {
                throw new InvalidArgumentException('A fixed minimum needs an amount of $0.00 or more.');
            }
        } else {
            if ($minimumPercentMilli === null || $minimumPercentMilli < 0 || $minimumPercentMilli > 100000) {
                throw new InvalidArgumentException('A percentage minimum needs a percentage from 0 to 100.');
            }
            if ($minimumFloor === null || $minimumFloor->isNegative()) {
                throw new InvalidArgumentException('A percentage minimum needs a floor of $0.00 or more.');
            }
        }

        if ($dueDay !== null && ($dueDay < 1 || $dueDay > 31)) {
            throw new InvalidArgumentException('The due day must be from 1 to 31.');
        }
    }

    /** The rate a month uses, in thousandths of a percent, and whether it is the promotional one. */
    public function rateFor(string $month): array
    {
        if ($this->promoUntil !== null && Months::lastDay($month) <= $this->promoUntil) {
            return [(int) $this->promoAprMilli, true];
        }

        return [$this->aprMilli, false];
    }

    private static function checkRate(int $milli, string $what): void
    {
        if ($milli < 0 || $milli > self::MAX_APR_MILLI) {
            throw new InvalidArgumentException("{$what} must be from 0 to 999.999%.");
        }
    }
}
