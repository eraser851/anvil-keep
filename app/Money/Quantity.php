<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An exact quantity of a security or a coin (Keep 0.5, plan decision Y4).
 *
 * A quantity has exactly as many decimal places as its security's scale: 6
 * for shares and funds, 8 for coins by default, up to 18 (Ethereum-like
 * tokens). It is held by brick/math and never passes through a floating-point
 * number. The database keeps it as text in plain decimal form at that scale
 * ({@see self::toPlainString()}: "0.12345678", "5.000000"), and never adds it
 * up, compares it or sorts it in SQL (scripts/check-quantities.php).
 *
 * Nothing is ever rounded silently: a quantity with more places than its scale
 * is refused ({@see self::of()}). The two places that cut a quantity say so:
 * a split ({@see self::split()}, the part below the scale is returned as
 * dropped), and a share of money ({@see self::shareOf()}, rounded half up to
 * the cent, once).
 */
final class Quantity implements JsonSerializable, Stringable
{
    /** The most decimal places a quantity can have. */
    public const MAX_SCALE = 18;

    /**
     * The most digits before the decimal point a quantity read with of() can
     * have (Keep 0.5, step 13). The columns that hold quantities are 50
     * characters: a minus, 15 digits, the point and 18 places are 35, and a
     * split of up to 999,999,999 for 1 adds 9 digits (44). SQLite would keep a
     * longer text; MySQL and MariaDB refuse it, so Keep refuses it first.
     */
    public const MAX_WHOLE_DIGITS = 15;

    /** AmountException's code when a quantity has more than MAX_WHOLE_DIGITS before the point. */
    public const TOO_LARGE = 1;

    private function __construct(private readonly BigDecimal $value) {}

    /**
     * From a plain decimal number such as "0.05" or "-12.5", or a whole number,
     * at a scale of 0 to 18. It must not have more places than the scale (zeros
     * at the end don't count); it is refused, not rounded.
     */
    public static function of(BigDecimal|string|int $quantity, int $scale): self
    {
        self::checkScale($scale);

        if (is_string($quantity) && preg_match('/^-?\d+(\.\d+)?$/', $quantity) !== 1) {
            throw new AmountException("\"{$quantity}\" is not a quantity. Use digits and one decimal point, such as 12.5.");
        }

        try {
            $decimal = $quantity instanceof BigDecimal ? $quantity : BigDecimal::of((string) $quantity);
            $scaled = $decimal->toScale($scale, RoundingMode::Unnecessary);
        } catch (MathException $e) {
            throw new AmountException(sprintf(
                '"%s" has more than %d decimal %s.',
                (string) $quantity,
                $scale,
                $scale === 1 ? 'place' : 'places',
            ), 0, $e);
        }

        if ($scaled->abs()->isGreaterThanOrEqualTo(BigDecimal::ten()->power(self::MAX_WHOLE_DIGITS))) {
            throw new AmountException(sprintf('"%s" is too large. Keep takes quantities under 1,000,000,000,000,000.', (string) $quantity), self::TOO_LARGE);
        }

        return new self($scaled);
    }

    public static function zero(int $scale): self
    {
        return self::of(0, $scale);
    }

    /**
     * Add up quantities of one scale.
     *
     * @param  iterable<self>  $quantities
     */
    public static function sum(iterable $quantities, int $scale): self
    {
        $total = self::zero($scale);

        foreach ($quantities as $quantity) {
            $total = $total->plus($quantity);
        }

        return $total;
    }

    public function scale(): int
    {
        return $this->value->getScale();
    }

    public function decimal(): BigDecimal
    {
        return $this->value;
    }

    public function plus(self $other): self
    {
        $this->sameScale($other);

        return new self($this->value->plus($other->value));
    }

    public function minus(self $other): self
    {
        $this->sameScale($other);

        return new self($this->value->minus($other->value));
    }

    public function negated(): self
    {
        return new self($this->value->negated());
    }

    public function abs(): self
    {
        return new self($this->value->abs());
    }

    public function isZero(): bool
    {
        return $this->value->isZero();
    }

    public function isNegative(): bool
    {
        return $this->value->isNegative();
    }

    public function isPositive(): bool
    {
        return $this->value->isPositive();
    }

    public function compareTo(self $other): int
    {
        $this->sameScale($other);

        return $this->value->compareTo($other->value);
    }

    public function equals(self $other): bool
    {
        return $this->scale() === $other->scale() && $this->value->isEqualTo($other->value);
    }

    public function min(self $other): self
    {
        return $this->compareTo($other) <= 0 ? $this : $other;
    }

    /**
     * A split: this quantity x new / old, exact at the scale (plan section D).
     * What a reverse split leaves below the scale is cut off and returned as
     * the second part, so it can be listed ("0.000001 dropped by the split").
     * The dropped part is an exact fraction (1 share split 1 for 3 drops a
     * third of a share, which no decimal holds), zero when nothing is dropped.
     *
     * @return array{0: self, 1: BigRational} the quantity after the split, and what was dropped (in units after the split)
     */
    public function split(int $new, int $old): array
    {
        if ($new < 1 || $old < 1) {
            throw new InvalidArgumentException('A split needs a ratio of two whole numbers above zero.');
        }

        $exact = BigRational::of($this->value)->multipliedBy($new)->dividedBy($old);
        $kept = $this->value->multipliedBy($new)->dividedBy($old, $this->scale(), RoundingMode::Down);

        return [new self($kept), $exact->minus($kept)];
    }

    /**
     * What a split dropped ({@see self::split()}), written exactly: as a plain
     * decimal when it has one ("0.0000004"), else as a fraction in lowest
     * terms ("1/3,000,000": a third of a millionth has no exact decimal).
     * Never through a floating-point number, never rounded.
     */
    public static function fractionText(BigRational $fraction): string
    {
        try {
            return (string) $fraction->toBigDecimal();
        } catch (MathException) {
            $group = static fn (string $digits): string => (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $digits);

            return ($fraction->isNegative() ? '-' : '').$group((string) $fraction->getNumerator()->abs()).'/'.$group((string) $fraction->getDenominator());
        }
    }

    /**
     * This quantity's share of an amount that belongs to the whole: amount x
     * this / whole, worked exactly and rounded once, half up (away from zero)
     * to the cent. "Part of a lot" and "a sale across lots" (plan section D):
     * 1,503.27 x 4 / 10 = 601.308, so $601.31.
     */
    public function shareOf(Money $amount, self $whole): Money
    {
        $this->sameScale($whole);

        if ($whole->isZero()) {
            throw new InvalidArgumentException('A share of nothing: the whole quantity is zero.');
        }

        $share = BigInteger::of($amount->minor())
            ->toBigDecimal()
            ->multipliedBy($this->value)
            ->dividedBy($whole->value, 0, RoundingMode::HalfUp);

        return Money::ofMinor($share->toBigInteger());
    }

    /** "0.12345678", "5.000000": exactly the scale's places. What the database stores. */
    public function toPlainString(): string
    {
        return (string) $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->toPlainString();
    }

    public function __toString(): string
    {
        return $this->toPlainString();
    }

    private function sameScale(self $other): void
    {
        if ($this->scale() !== $other->scale()) {
            throw new InvalidArgumentException(sprintf('Quantities of different scales (%d and %d) cannot be worked together.', $this->scale(), $other->scale()));
        }
    }

    private static function checkScale(int $scale): void
    {
        if ($scale < 0 || $scale > self::MAX_SCALE) {
            throw new InvalidArgumentException("A quantity has 0 to 18 decimal places, not {$scale}.");
        }
    }
}
