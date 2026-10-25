<?php

namespace App\Money;

/**
 * An amount typed into a form (mockup question KM14).
 *
 * The form asks "Money out" or "Money in" and a positive amount, so nobody has
 * to remember which sign means what. A minus sign typed into the amount also
 * means money out, whichever choice is ticked. The result is stored signed
 * (plan decision K3): minus for money out, plus for money in.
 */
final class AmountEntry
{
    public const OUT = 'out';

    public const IN = 'in';

    /**
     * @param  string  $direction  "out" or "in"
     *
     * @throws AmountException with a plain reason
     */
    public static function read(string $direction, string $text): Money
    {
        if (! in_array($direction, [self::OUT, self::IN], true)) {
            throw new AmountException('Choose Money out or Money in.');
        }

        if (trim($text) === '') {
            throw new AmountException('Enter an amount.');
        }

        $amount = AmountParser::parse($text);

        if ($amount->isZero()) {
            throw new AmountException('Enter an amount more than zero.');
        }

        if ($amount->isNegative()) {
            return $amount;
        }

        return $direction === self::OUT ? $amount->negated() : $amount;
    }

    /**
     * An opening balance typed as an amount and "I had this much" or "I owed
     * this much" (the account form): owed is stored as a minus balance.
     *
     * @param  bool  $owed  true for "I owed this much"
     */
    public static function balance(string $text, bool $owed): Money
    {
        $amount = trim($text) === '' ? Money::zero() : AmountParser::parse($text);

        if ($amount->isNegative()) {
            return $amount;
        }

        return $owed ? $amount->negated() : $amount;
    }
}
