<?php

namespace App\Invest;

use App\Money\Money;
use App\Money\Quantity;

/**
 * A lot as the replay leaves it (App\Invest\Replay), one row of the derived
 * lots table: what an account holds of a security from one origin.
 *
 * - originActivityId: the activity that made it (a buy, an opening position,
 *   a reinvestment, received coins, the coin got in a trade). A lot moved
 *   between your own accounts keeps its origin, its date and its basis.
 * - quantityOriginal and basisOriginal: what it came into this account with,
 *   before any split; quantityOpen and basisOpen: what is still open (zero
 *   for a closed lot). For a fund at average cost basisOpen is the lot's
 *   share of the pool.
 * - basisUnknown: shares moved in with no basis; both bases are null.
 * - sequence: the order the lots were made in, which breaks ties between lots
 *   acquired on the same day (first in, first out).
 */
final readonly class Lot
{
    public function __construct(
        public int|string $accountId,
        public int|string $securityId,
        public int|string $originActivityId,
        public string $acquiredOn,
        public Quantity $quantityOriginal,
        public Quantity $quantityOpen,
        public ?Money $basisOriginal,
        public ?Money $basisOpen,
        public bool $basisUnknown,
        public int $sequence,
    ) {}

    public function isOpen(): bool
    {
        return ! $this->quantityOpen->isZero();
    }
}
