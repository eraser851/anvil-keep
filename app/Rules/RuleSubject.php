<?php

namespace App\Rules;

use App\Models\Transaction;
use App\Money\Money;
use App\Payees\TidyNames;

/**
 * What a rule looks at: the bank's text, the tidy payee, the account, the
 * signed amount, and whether it is already a transfer. A transaction, or a
 * row of a file before it is imported.
 */
final class RuleSubject
{
    public function __construct(
        public readonly ?string $bankText,
        public readonly ?string $payee,
        public readonly int $accountId,
        public readonly Money $amount,
        public readonly bool $isTransfer = false,
    ) {}

    public static function of(Transaction $transaction): self
    {
        return new self(
            $transaction->bank_text,
            $transaction->bank_text === null ? $transaction->payee : TidyNames::tidy($transaction->bank_text),
            $transaction->account_id,
            $transaction->amount(),
            $transaction->isTransfer(),
        );
    }

    public static function row(?string $bankText, int $accountId, Money $amount): self
    {
        return new self($bankText, $bankText === null ? null : TidyNames::tidy($bankText), $accountId, $amount);
    }
}
