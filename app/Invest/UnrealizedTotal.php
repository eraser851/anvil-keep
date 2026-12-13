<?php

namespace App\Invest;

use App\Money\Money;

/**
 * Holdings' values added up, per account or in all (plan section H): the
 * value, the open basis and the gain of the holdings whose basis is known
 * (a holding with a lot of unknown basis is left out, as its gain is), and
 * the gain as a percentage of that basis, half up to one decimal.
 */
final readonly class UnrealizedTotal
{
    public function __construct(
        public Money $value,
        public Money $basisOpen,
        public Money $gain,
        public ?string $gainPercent,
    ) {}

    /** @param  iterable<HoldingValue>  $holdings */
    public static function of(iterable $holdings): self
    {
        $value = Money::zero();
        $basis = Money::zero();
        $gain = Money::zero();

        foreach ($holdings as $holding) {
            if ($holding->gain === null || $holding->basisOpen === null) {
                continue;
            }

            $value = $value->plus($holding->value);
            $basis = $basis->plus($holding->basisOpen);
            $gain = $gain->plus($holding->gain);
        }

        return new self($value, $basis, $gain, HoldingValue::percent($gain, $basis));
    }
}
