<?php

namespace App\Imports\Ofx;

/**
 * How an OFX or QFX file names one account: the institution's id, the bank's
 * routing id (bank accounts only), the account number and its type.
 *
 * Keep matches accounts by a hash of these (key()), and keeps only the last
 * four digits in readable form, so a full account number is never stored.
 */
final class OfxAccountRef
{
    public const BANK = 'bank';

    public const CARD = 'card';

    /**
     * @param  string  $statementKind  bank or card
     * @param  string|null  $institutionId  FID, or the QFX INTU.BID
     * @param  string|null  $institutionName  ORG
     * @param  string|null  $bankId  BANKID (a routing number), for a bank account
     * @param  string  $accountId  ACCTID, as the file gives it
     * @param  string|null  $accountType  ACCTTYPE: CHECKING, SAVINGS, MONEYMRKT, CREDITLINE or CD
     */
    public function __construct(
        public readonly string $statementKind,
        public readonly ?string $institutionId,
        public readonly ?string $institutionName,
        public readonly ?string $bankId,
        public readonly string $accountId,
        public readonly ?string $accountType,
    ) {}

    /** The SHA-256 the ids are remembered by. */
    public function key(): string
    {
        $parts = [
            $this->statementKind,
            strtoupper(trim((string) $this->institutionId)),
            self::digits((string) $this->bankId),
            self::digits($this->accountId),
        ];

        return hash('sha256', implode('|', $parts));
    }

    /** The last four characters of the account number, or null when it is shorter. */
    public function lastFour(): ?string
    {
        $digits = self::digits($this->accountId);

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }

    /** The account number without spaces, dashes or other separators, in upper case. */
    private static function digits(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }
}
