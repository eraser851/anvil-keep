<?php

namespace App\Accounts;

/**
 * The kinds of account (plan item 4). Credit cards and loans are money you
 * owe, so their balances are usually minus amounts; every kind follows the
 * same sign rule (mockup question KM2).
 */
enum AccountKind: string
{
    case Checking = 'checking';
    case Savings = 'savings';
    case Credit = 'credit';
    case Cash = 'cash';
    case Loan = 'loan';
    case Other = 'other';

    /** "Credit card", as the account form says it. */
    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Checking',
            self::Savings => 'Savings',
            self::Credit => 'Credit card',
            self::Cash => 'Cash',
            self::Loan => 'Loan',
            self::Other => 'Other',
        };
    }

    /** "Credit cards", as a heading over several. */
    public function plural(): string
    {
        return match ($this) {
            self::Credit => 'Credit cards',
            self::Loan => 'Loans',
            default => $this->label(),
        };
    }

    /** Checking, savings and cash add up to Cash on Home. */
    public function isCash(): bool
    {
        return in_array($this, [self::Checking, self::Savings, self::Cash], true);
    }
}
