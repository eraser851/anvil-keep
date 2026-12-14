<?php

namespace App\Accounts;

/**
 * The kinds of account (plan item 4). Credit cards and loans are money you
 * owe, so their balances are usually minus amounts; every kind follows the
 * same sign rule (mockup question KM2).
 *
 * Keep 0.5 adds the four investment kinds (plan section A, decision Y2):
 * brokerage, retirement, crypto exchange and crypto wallet. An investment
 * account has cash, as every account has, and holdings made of lots. An HSA
 * uses Retirement; there is no HSA kind (December 13, 2026).
 */
enum AccountKind: string
{
    case Checking = 'checking';
    case Savings = 'savings';
    case Credit = 'credit';
    case Cash = 'cash';
    case Loan = 'loan';
    case Other = 'other';
    case Brokerage = 'brokerage';
    case Retirement = 'retirement';
    case CryptoExchange = 'crypto_exchange';
    case CryptoWallet = 'crypto_wallet';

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
            self::Brokerage => 'Brokerage',
            self::Retirement => 'Retirement',
            self::CryptoExchange => 'Crypto exchange',
            self::CryptoWallet => 'Crypto wallet',
        };
    }

    /** "Credit cards", as a heading over several. */
    public function plural(): string
    {
        return match ($this) {
            self::Credit => 'Credit cards',
            self::Loan => 'Loans',
            self::Brokerage => 'Brokerage accounts',
            self::Retirement => 'Retirement accounts',
            self::CryptoExchange => 'Crypto exchanges',
            self::CryptoWallet => 'Crypto wallets',
            default => $this->label(),
        };
    }

    /** Checking, savings and cash add up to Cash on Home. */
    public function isCash(): bool
    {
        return in_array($this, [self::Checking, self::Savings, self::Cash], true);
    }

    /** Brokerage, retirement, crypto exchange and crypto wallet: an account that holds investments. */
    public function isInvestment(): bool
    {
        return in_array($this, self::investment(), true);
    }

    /** The "Tax-advantaged" tick starts on for a retirement account (an HSA is one), off for the rest. */
    public function taxAdvantagedByDefault(): bool
    {
        return $this === self::Retirement;
    }

    /** @return list<self> the kinds the account form lists under "Banking" */
    public static function banking(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $kind): bool => ! $kind->isInvestment()));
    }

    /** @return list<self> the kinds the account form lists under "Investments" */
    public static function investment(): array
    {
        return [self::Brokerage, self::Retirement, self::CryptoExchange, self::CryptoWallet];
    }
}
