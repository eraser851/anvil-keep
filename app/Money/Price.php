<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;
use Stringable;

/**
 * The price of one unit of a security or a coin, in the install's currency
 * (Keep 0.5, plan decisions Y4 and Y5): an exact decimal with up to 12 places,
 * because a coin can trade at $0.000001234.
 *
 * Like a quantity it never passes through a floating-point number, and the
 * database keeps it as text: always with exactly 12 places
 * ({@see self::toPlainString()}: "28.620000000000"), so one price has one
 * spelling. A price is never added up, compared or sorted in SQL.
 *
 * Money worked out from a price is rounded once, at the end
 * ({@see self::valueOf()}).
 */
final class Price implements JsonSerializable, Stringable
{
    /** Decimal places a price has. */
    public const SCALE = 12;

    /**
     * The most digits before the decimal point (Keep 0.5, step 13): 15
     * digits, the point and 12 places are 28 characters, within the 40 of the
     * price columns. SQLite would keep a longer text; MySQL and MariaDB refuse
     * it, so Keep refuses it first.
     */
    public const MAX_WHOLE_DIGITS = 15;

    private function __construct(private readonly BigDecimal $value) {}

    /**
     * From a plain decimal number such as "104872.35" or "0.000001234": zero
     * or more, with up to 12 places (zeros at the end don't count). Anything
     * else is refused, never rounded.
     */
    public static function of(BigDecimal|string|int $price): self
    {
        if (is_string($price) && preg_match('/^\d+(\.\d+)?$/', $price) !== 1) {
            throw new AmountException("\"{$price}\" is not a price. Use digits and one decimal point, such as 28.62.");
        }

        try {
            $decimal = ($price instanceof BigDecimal ? $price : BigDecimal::of((string) $price))->toScale(self::SCALE, RoundingMode::Unnecessary);
        } catch (MathException $e) {
            throw new AmountException(sprintf('"%s" has more than %d decimal places.', (string) $price, self::SCALE), 0, $e);
        }

        if ($decimal->isNegative()) {
            throw new AmountException("\"{$price}\" is below zero. A price is zero or more.");
        }

        if ($decimal->isGreaterThanOrEqualTo(BigDecimal::ten()->power(self::MAX_WHOLE_DIGITS))) {
            throw new AmountException(sprintf('"%s" is too large. Keep takes prices under 1,000,000,000,000,000.', (string) $price));
        }

        return new self($decimal);
    }

    public function decimal(): BigDecimal
    {
        return $this->value;
    }

    public function isZero(): bool
    {
        return $this->value->isZero();
    }

    public function equals(self $other): bool
    {
        return $this->value->isEqualTo($other->value);
    }

    public function compareTo(self $other): int
    {
        return $this->value->compareTo($other->value);
    }

    /**
     * The value of a quantity at this price: quantity x price worked exactly,
     * then rounded once, half up (away from zero), to the currency's smallest
     * unit. 2.5 x $123.456789 = $308.6419725, so $308.64 (plan section B). A
     * holding is valued whole, not lot by lot (Tony, December 13, 2026).
     */
    public function valueOf(Quantity $quantity): Money
    {
        $exact = $quantity->decimal()->multipliedBy($this->value);

        return Money::of($exact->toScale(Currency::current()->digits, RoundingMode::HalfUp));
    }

    /** "28.620000000000": exactly 12 places. What the database stores. */
    public function toPlainString(): string
    {
        return (string) $this->value;
    }

    /** "28.62", "0.000001234": the price without the zeros at the end, at least the currency's places. */
    public function plain(): string
    {
        $digits = Currency::current()->digits;
        $short = $this->value->strippedOfTrailingZeros();

        return (string) ($short->getScale() < $digits ? $short->toScale($digits) : $short);
    }

    /**
     * "$28.62", "$104,872.35", "$2,712.987654321": the price as the investment
     * pages show it, with the currency's symbol and thousands separators in
     * the whole part, never rounded.
     */
    public function format(): string
    {
        [$whole, $fraction] = array_pad(explode('.', $this->plain(), 2), 2, '');
        $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return Currency::current()->symbol.$whole.($fraction === '' ? '' : '.'.$fraction);
    }

    public function jsonSerialize(): string
    {
        return $this->toPlainString();
    }

    public function __toString(): string
    {
        return $this->toPlainString();
    }
}
