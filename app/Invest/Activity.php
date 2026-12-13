<?php

namespace App\Invest;

/**
 * One investment activity as the replay reads it (App\Invest\Replay): a row
 * of investment_activities with its lot picks, or a fixture's activity. Ids
 * are the database's numbers or, in a test, any unique keys.
 *
 * Quantities are plain decimal text, read at the security's scale by the
 * replay. Money is whole cents and always a plus amount (the kind gives the
 * direction):
 *
 * - amountMinor: a buy's cost, a sale's proceeds, a dividend, interest, a
 *   stand-alone fee, cash in lieu, a trade's dollar value, or received coins'
 *   value when received;
 * - feeMinor: a buy's or a sale's fee, a trade's fee, or the dollar value of a
 *   transfer's network fee (null when none was given);
 * - basisMinor: an opening position's basis (null with basisUnknown).
 */
final readonly class Activity
{
    /**
     * @param  list<array{origin: int|string, quantity: string}>|null  $picks  a sale's chosen lots, in the order given, by the activity that made each lot
     */
    public function __construct(
        public int|string $id,
        public int|string $accountId,
        public ActivityKind $kind,
        public string $date,
        public int|string|null $securityId = null,
        public ?string $quantity = null,
        public ?int $amountMinor = null,
        public ?int $feeMinor = null,
        public ?int $basisMinor = null,
        public bool $basisUnknown = false,
        public ?string $acquiredOn = null,
        public ?int $ratioNew = null,
        public ?int $ratioOld = null,
        public int|string|null $otherAccountId = null,
        public int|string|null $peerActivityId = null,
        public int|string|null $otherSecurityId = null,
        public ?string $otherQuantity = null,
        public ?string $feeQuantity = null,
        public ?array $picks = null,
    ) {}
}
