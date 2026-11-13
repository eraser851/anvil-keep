<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;
use Stringable;

/**
 * An exact amount of money in the install's currency.
 *
 * It is a decimal number with exactly as many digits after the point as the
 * currency has (two for US dollars), held by brick/math, so no amount ever
 * passes through a floating-point number. A plus amount is money in, a minus
 * amount is money out (plan decision K3), and a balance that is owed, such as
 * a credit card's, is a minus amount.
 *
 * The database keeps the amount as a whole number of the smallest unit
 * ({@see self::minor()}), which every engine adds up exactly.
 */
final class Money implements JsonSerializable, Stringable
{
    /** The true minus sign used for display ("−$86.43"), as the mockups show. */
    public const MINUS = "\u{2212}";

    private function __construct(private readonly BigDecimal $value) {}

    public static function zero(): self
    {
        return self::ofMinor(0);
    }

    /** From a whole number of the smallest unit, for example 3046 cents. */
    public static function ofMinor(int|string|BigInteger $minor): self
    {
        try {
            return new self(BigDecimal::ofUnscaledValue(BigInteger::of($minor), Currency::current()->digits));
        } catch (MathException $e) {
            throw new AmountException("\"{$minor}\" is not a whole number of cents.", 0, $e);
        }
    }

    /**
     * From a plain decimal number such as "-1284.57" or "12.5". It must not
     * have more digits after the point than the currency has: nothing is ever
     * rounded silently.
     */
    public static function of(BigDecimal|string|int $amount): self
    {
        $digits = Currency::current()->digits;

        try {
            $decimal = $amount instanceof BigDecimal ? $amount : BigDecimal::of((string) $amount);
        } catch (MathException $e) {
            throw new AmountException("\"{$amount}\" is not an amount.", 0, $e);
        }

        try {
            return new self($decimal->toScale($digits, RoundingMode::Unnecessary));
        } catch (MathException $e) {
            throw new AmountException(sprintf(
                '"%s" has more than %d %s after the decimal point.',
                (string) $amount,
                $digits,
                $digits === 1 ? 'digit' : 'digits',
            ), 0, $e);
        }
    }

    /**
     * Add up a list of amounts.
     *
     * @param  iterable<self>  $amounts
     */
    public static function sum(iterable $amounts): self
    {
        $total = self::zero();

        foreach ($amounts as $amount) {
            $total = $total->plus($amount);
        }

        return $total;
    }

    /** The whole number of the smallest unit: what the database stores. */
    public function minor(): int
    {
        try {
            return $this->value->getUnscaledValue()->toInt();
        } catch (MathException $e) {
            throw new AmountException('The amount '.$this->plain().' is too large.', 0, $e);
        }
    }

    public function decimal(): BigDecimal
    {
        return $this->value;
    }

    public function plus(self $other): self
    {
        return new self($this->value->plus($other->value));
    }

    public function minus(self $other): self
    {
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

    public function equals(self $other): bool
    {
        return $this->value->isEqualTo($other->value);
    }

    public function compareTo(self $other): int
    {
        return $this->value->compareTo($other->value);
    }

    /** "-1284.57": a plain decimal, for history records and files. */
    public function toPlainString(): string
    {
        return (string) $this->value;
    }

    /** "1,284.57": the size of the amount with thousands separators, no sign. */
    public function plain(): string
    {
        $text = (string) $this->value->abs();
        [$whole, $fraction] = str_contains($text, '.') ? explode('.', $text, 2) : [$text, ''];
        $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    /** "$1,234.56" or "−$1,234.56": a balance or an amount as Keep shows it. */
    public function format(): string
    {
        return ($this->isNegative() ? self::MINUS : '').Currency::current()->symbol.$this->plain();
    }

    /** "+$3,184.22", "−$86.43" or "$0.00": an amount with its direction. */
    public function formatSigned(): string
    {
        $sign = $this->isNegative() ? self::MINUS : ($this->isPositive() ? '+' : '');

        return $sign.Currency::current()->symbol.$this->plain();
    }

    /** "$500.00" whatever the sign: a transfer shown once (mockup question KM1). */
    public function formatUnsigned(): string
    {
        return Currency::current()->symbol.$this->plain();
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
