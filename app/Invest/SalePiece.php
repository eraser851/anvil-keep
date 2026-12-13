<?php

namespace App\Invest;

use App\Money\Money;
use App\Money\Quantity;

/**
 * One piece of a sale: the part of one lot that a sale, the coin given in a
 * trade, cash in lieu or a transfer's network fee took (plan section D).
 * proceeds is its share of the net proceeds; basis is null when the lot's
 * basis is unknown ("basis missing"). One row of the derived sale_pieces
 * table.
 */
final readonly class SalePiece
{
    public function __construct(
        public int|string $saleActivityId,
        public ActivityKind $saleKind,
        public int|string $accountId,
        public int|string $securityId,
        public int|string $originActivityId,
        public Quantity $quantity,
        public Money $proceeds,
        public ?Money $basis,
        public string $acquiredOn,
        public string $soldOn,
        public Term $term,
    ) {}

    /** Net proceeds less basis; null when the basis is missing. */
    public function gain(): ?Money
    {
        return $this->basis === null ? null : $this->proceeds->minus($this->basis);
    }
}
