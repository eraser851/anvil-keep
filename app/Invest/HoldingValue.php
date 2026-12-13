<?php

namespace App\Invest;

use App\Money\Money;
use App\Money\Price;
use App\Money\Quantity;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * A holding's value on a date, and its unrealized gain (Keep 0.5, plan
 * section F and H, decisions Y5 and Y13, Tony's answers of December 13, 2026):
 *
 * - value = the WHOLE holding's quantity x the latest price on or before the
 *   date, rounded once, half up, to the cent (not lot by lot, so the lots'
 *   own values can differ from it by a cent);
 * - unrealized gain = the value less the sum of its open lots' basis, and as
 *   a percentage of that basis, rounded half up to one decimal;
 * - never priced: valued at its open basis, "at cost (no price)", gain $0.00
 *   and no percent (shown "—"); with a lot whose basis is unknown as well,
 *   valued at the basis that is known, "basis missing and never priced";
 * - a lot with an unknown basis leaves the holding's basis and gain unknown.
 */
final readonly class HoldingValue
{
    public const AT_COST = 'at cost (no price)';

    public const MISSING_AND_NEVER_PRICED = 'basis missing and never priced';

    public function __construct(
        public Quantity $quantity,
        public ?Price $price,
        public ?string $priceDate,
        /** The price is from an earlier day than the one valued ("price from Oct 3"). */
        public bool $oldPrice,
        public Money $value,
        /** Null when a lot's basis is unknown. */
        public ?Money $basisOpen,
        public ?Money $gain,
        /** "11.5", "-0.9"; null for no percent (never priced, a basis of zero, or the basis unknown). */
        public ?string $gainPercent,
        public ?string $label,
    ) {}

    /**
     * @param  list<Lot>  $openLots  the holding's open lots
     * @param  array{date: string, price: Price}|null  $price  the latest price on or before the date, if any
     */
    public static function of(array $openLots, int $scale, ?array $price, string $date): self
    {
        $quantity = Quantity::sum(array_map(static fn (Lot $lot): Quantity => $lot->quantityOpen, $openLots), $scale);
        $known = Money::zero();
        $missing = false;

        foreach ($openLots as $lot) {
            if ($lot->basisOpen === null) {
                $missing = true;
            } else {
                $known = $known->plus($lot->basisOpen);
            }
        }

        $basis = $missing ? null : $known;

        if ($price === null) {
            return new self($quantity, null, null, false, $known, $basis, $basis === null ? null : Money::zero(), null, $missing ? self::MISSING_AND_NEVER_PRICED : self::AT_COST);
        }

        $value = $price['price']->valueOf($quantity);
        $gain = $basis === null ? null : $value->minus($basis);

        return new self(
            $quantity,
            $price['price'],
            $price['date'],
            $price['date'] !== $date,
            $value,
            $basis,
            $gain,
            $gain === null || $basis === null ? null : self::percent($gain, $basis),
            null,
        );
    }

    /** A gain as a percentage of its basis, half up to one decimal ("15.9"); null on a basis of zero. */
    public static function percent(Money $gain, Money $basis): ?string
    {
        if ($basis->isZero()) {
            return null;
        }

        $tenths = BigInteger::of($gain->minor())->multipliedBy(1000)->toBigDecimal()->dividedBy($basis->minor(), 0, RoundingMode::HalfUp);

        return (string) $tenths->toBigDecimal()->withPointMovedLeft(1);
    }
}
