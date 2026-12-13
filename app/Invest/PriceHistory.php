<?php

namespace App\Invest;

use App\Money\Price;

/**
 * Prices by security and date, and the latest one on or before a day (plan
 * section F, decision Y13): what a holding is valued at. An old price keeps
 * its date, so a page can say "price from Oct 3".
 */
final class PriceHistory
{
    /** @var array<int|string, array<string, Price>> security => date => price, dates in order */
    private array $prices = [];

    public function add(int|string $securityId, string $date, Price $price): void
    {
        $this->prices[$securityId][$date] = $price;
        ksort($this->prices[$securityId], SORT_STRING);
    }

    /** @return array{date: string, price: Price}|null */
    public function on(int|string $securityId, string $date): ?array
    {
        $found = null;

        foreach ($this->prices[$securityId] ?? [] as $day => $price) {
            if ($day > $date) {
                break;
            }

            $found = ['date' => (string) $day, 'price' => $price];
        }

        return $found;
    }
}
