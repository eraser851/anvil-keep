<?php

namespace App\Invest;

/**
 * What a security is (Keep 0.5, plan section B), and how many decimal places
 * its quantities have unless set otherwise: 6 for shares, funds and bonds, 8
 * for coins (any coin can be set up to 18).
 */
enum SecurityType: string
{
    case Stock = 'stock';
    case Fund = 'fund';
    case Etf = 'etf';
    case Bond = 'bond';
    case Crypto = 'crypto';
    case Other = 'other';

    public function defaultScale(): int
    {
        return $this === self::Crypto ? 8 : 6;
    }

    /** Average cost is for funds and exchange-traded funds only (decision Y6). */
    public function allowsAverageCost(): bool
    {
        return in_array($this, [self::Fund, self::Etf], true);
    }
}
