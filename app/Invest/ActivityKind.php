<?php

namespace App\Invest;

/**
 * The kinds of investment activity (Keep 0.5, plan section C), and the order
 * they take on one day (written once, used everywhere): splits, symbol
 * changes, then transfers in, opening positions, buys, reinvestments,
 * received, trades, sells, cash in lieu, transfers out; then the kinds that
 * move no lot (dividends, interest, fees); then the order they were entered.
 */
enum ActivityKind: string
{
    case Buy = 'buy';
    case Sell = 'sell';
    case Dividend = 'dividend';
    case ReinvestedDividend = 'reinvested_dividend';
    case Interest = 'interest';
    case Fee = 'fee';
    case Split = 'split';
    case CashInLieu = 'cash_in_lieu';
    case SymbolChange = 'symbol_change';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case Received = 'received';
    case Trade = 'trade';
    case Opening = 'opening';

    /** "Reinvested dividend", as the activity list says it. */
    public function label(): string
    {
        return match ($this) {
            self::Buy => 'Buy',
            self::Sell => 'Sell',
            self::Dividend => 'Dividend',
            self::ReinvestedDividend => 'Reinvested dividend',
            self::Interest => 'Interest',
            self::Fee => 'Fee',
            self::Split => 'Split',
            self::CashInLieu => 'Cash in lieu',
            self::SymbolChange => 'Symbol change',
            self::TransferOut => 'Transfer out',
            self::TransferIn => 'Transfer in',
            self::Received => 'Received',
            self::Trade => 'Trade, coin for coin',
            self::Opening => 'Opening position',
        };
    }

    /** Whether it takes lots: a sale, cash in lieu, the coin given in a trade (and a transfer's network fee). */
    public function sells(): bool
    {
        return in_array($this, [self::Sell, self::CashInLieu, self::Trade], true);
    }

    /** Its place among one day's activities, lowest first. */
    public function dayOrder(): int
    {
        return match ($this) {
            self::Split => 0,
            self::SymbolChange => 1,
            self::TransferIn => 2,
            self::Opening => 3,
            self::Buy => 4,
            self::ReinvestedDividend => 5,
            self::Received => 6,
            self::Trade => 7,
            self::Sell => 8,
            self::CashInLieu => 9,
            self::TransferOut => 10,
            self::Dividend, self::Interest, self::Fee => 11,
        };
    }
}
