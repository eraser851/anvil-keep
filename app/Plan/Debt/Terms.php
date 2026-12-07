<?php

namespace App\Plan\Debt;

use App\Money\Money;
use DateTimeImmutable;
use DateTimeInterface;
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

    /**
     * Terms from a debt_terms row or a plan's copy of them (debt_plan_debts),
     * as an array or an object with the same columns.
     *
     * @param  array<string, mixed>|object  $row
     */
    public static function fromRow(array|object $row): self
    {
        $row = (array) $row;
        $day = $row['promo_until'] ?? null;

        if ($day instanceof DateTimeInterface) {
            $day = $day->format('Y-m-d');
        }

        return new self(
            aprMilli: (int) $row['apr_milli'],
            method: InterestMethod::from((string) $row['interest_method']),
            minimumRule: MinimumRule::from((string) $row['minimum_rule']),
            promoAprMilli: ($row['promo_apr_milli'] ?? null) === null ? null : (int) $row['promo_apr_milli'],
            promoUntil: $day === null ? null : substr((string) $day, 0, 10),
            rateCanChange: (bool) ($row['rate_can_change'] ?? false),
            minimumAmount: ($row['minimum_minor'] ?? null) === null ? null : Money::ofMinor((int) $row['minimum_minor']),
            minimumPercentMilli: ($row['minimum_percent_milli'] ?? null) === null ? null : (int) $row['minimum_percent_milli'],
            minimumFloor: ($row['minimum_floor_minor'] ?? null) === null ? null : Money::ofMinor((int) $row['minimum_floor_minor']),
            dueDay: ($row['due_day'] ?? null) === null ? null : (int) $row['due_day'],
        );
    }

    /**
     * The columns debt_terms and a plan's copy keep them in.
     *
     * @return array<string, int|string|bool|null>
     */
    public function columns(): array
    {
        $fixed = $this->minimumRule === MinimumRule::Fixed;

        return [
            'apr_milli' => $this->aprMilli,
            'interest_method' => $this->method->value,
            'promo_apr_milli' => $this->promoAprMilli,
            'promo_until' => $this->promoUntil,
            'rate_can_change' => $this->rateCanChange,
            'minimum_rule' => $this->minimumRule->value,
            'minimum_minor' => $fixed ? $this->minimumAmount?->minor() : null,
            'minimum_percent_milli' => $fixed ? null : $this->minimumPercentMilli,
            'minimum_floor_minor' => $fixed ? null : $this->minimumFloor?->minor(),
            'due_day' => $this->dueDay,
        ];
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
