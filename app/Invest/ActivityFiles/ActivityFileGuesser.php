<?php

namespace App\Invest\ActivityFiles;

use App\Accounts\AccountKind;
use App\Imports\Csv\CsvFile;
use App\Imports\Csv\DateFormat;
use App\Invest\PriceFiles\Numbers;

/**
 * Guesses how an activity file is read (Keep 0.5, plan step 10): each column
 * from its name (the date and the action from what they hold when the file
 * has no names), the date format and the decimal mark as a price file's are
 * guessed, which way the file signs a sale's quantity, and what each action
 * is, from the words brokers and exchanges commonly use. The guess is only a
 * start: the columns and actions step shows it beside the file's first rows,
 * and the review shows every row as Keep reads it.
 *
 * Actions are guessed only from whole words Keep knows ("Buy", "Reinvestment",
 * "Staking Reward"); anything else is unknown until the person says what it
 * is ("Journal", "Dust Conversion"). "Deposit" and "Withdrawal" are guessed as
 * transfers only in a crypto account: in a brokerage they usually move cash.
 */
final class ActivityFileGuesser
{
    /** Column names, normalized (lower case, single spaces), for each role, most likely first. */
    private const NAMES = [
        'id' => ['id', 'transaction id', 'trans id', 'txid', 'tx id', 'reference', 'ref', 'reference id', 'order id', 'activity id'],
        'date' => ['trade date', 'date', 'transaction date', 'activity date', 'run date', 'timestamp', 'time', 'date (utc)', 'settlement date', 'process date'],
        'action' => ['action', 'type', 'transaction type', 'activity', 'activity type', 'trans type', 'transaction', 'kind', 'operation'],
        'symbol' => ['symbol', 'ticker', 'asset', 'coin', 'security', 'symbol/cusip', 'instrument', 'currency', 'asset symbol'],
        'description' => ['description', 'security description', 'name', 'security name', 'details', 'memo', 'notes'],
        'quantity' => ['quantity', 'qty', 'shares', 'units', 'quantity transacted', 'asset amount'],
        'price' => ['price', 'price ($)', 'unit price', 'share price', 'price per share', 'spot price', 'execution price', 'price usd'],
        'amount' => ['amount', 'net amount', 'amount ($)', 'net cash', 'cash', 'total amount', 'net amount ($)', 'cash amount'],
        'value' => ['usd value', 'dollar value', 'value', 'value (usd)', 'usd amount', 'subtotal', 'value usd', 'total (usd)', 'usd'],
        'fee' => ['fee', 'fees', 'commission', 'commissions', 'fee ($)', 'fees ($)', 'commission ($)', 'fees & comm'],
        'fee_symbol' => ['fee asset', 'fee currency', 'fee coin', 'fee symbol'],
        'fee_quantity' => ['fee quantity', 'fee amount', 'fee qty'],
        'fee_value' => ['fee usd', 'fee value', 'fee (usd)', 'fee in usd', 'fee usd value', 'fee value (usd)'],
        'other_symbol' => ['other asset', 'to asset', 'received asset', 'asset received', 'other coin', 'to currency', 'other symbol'],
        'other_quantity' => ['other quantity', 'to quantity', 'received quantity', 'quantity received', 'other amount', 'to amount'],
    ];

    /** Action words, normalized, and the kind each is. */
    private const ACTIONS = [
        'buy' => 'buy', 'bought' => 'buy', 'purchase' => 'buy', 'you bought' => 'buy', 'market buy' => 'buy', 'limit buy' => 'buy',
        'sell' => 'sell', 'sold' => 'sell', 'sale' => 'sell', 'you sold' => 'sell', 'market sell' => 'sell', 'limit sell' => 'sell',
        'dividend' => 'dividend', 'cash dividend' => 'dividend', 'dividend received' => 'dividend', 'qualified dividend' => 'dividend', 'ordinary dividend' => 'dividend', 'div' => 'dividend',
        'reinvestment' => 'reinvested_dividend', 'dividend reinvestment' => 'reinvested_dividend', 'reinvest dividend' => 'reinvested_dividend', 'reinvested dividend' => 'reinvested_dividend', 'reinvest' => 'reinvested_dividend',
        'interest' => 'interest', 'credit interest' => 'interest', 'interest earned' => 'interest', 'interest income' => 'interest',
        'fee' => 'fee', 'fees' => 'fee', 'account fee' => 'fee', 'maintenance fee' => 'fee',
        'cash in lieu' => 'cash_in_lieu', 'cash-in-lieu' => 'cash_in_lieu',
        'staking reward' => 'received', 'staking' => 'received', 'staking rewards' => 'received', 'reward' => 'received', 'rewards income' => 'received', 'airdrop' => 'received',
        'convert' => 'trade', 'conversion' => 'trade', 'trade' => 'trade', 'swap' => 'trade',
    ];

    /** Only in a crypto exchange or wallet. */
    private const CRYPTO_ACTIONS = [
        'withdrawal' => 'transfer_out', 'withdraw' => 'transfer_out', 'send' => 'transfer_out', 'sent' => 'transfer_out', 'transfer out' => 'transfer_out',
        'deposit' => 'transfer_in', 'receive' => 'transfer_in', 'transfer in' => 'transfer_in',
    ];

    /**
     * @param  array<string, string>  $remembered  the account's actions already mapped
     * @return array{columns: array<string, string|null>, date_format: DateFormat, date_reason: string|null, decimal_mark: string, sign: string, actions: array<string, string>, unknown: list<string>, reason: string}
     */
    public function guess(CsvFile $file, AccountKind $kind, string $currency, array $remembered = []): array
    {
        $names = $file->columnNames();
        $hasHeader = $file->headerRow() !== null;
        $rows = $file->dataRows();
        $index = array_flip($names);
        $column = static fn (?string $name): array => $name === null ? [] : array_values(array_map(static fn (array $cells): string => trim((string) ($cells[$index[$name]] ?? '')), $rows));
        $normal = static fn (string $n): string => trim((string) preg_replace('/\s+/', ' ', mb_strtolower(str_replace('_', ' ', $n))));
        $columns = array_fill_keys(array_keys(ActivityMapping::ROLES), null);
        $taken = [];

        if ($hasHeader) {
            foreach (self::NAMES as $role => $wanted) {
                foreach ($wanted as $want) {
                    foreach ($names as $name) {
                        if ($columns[$role] === null && ! in_array($name, $taken, true) && $normal($name) === $want) {
                            $columns[$role] = $taken[] = $name;
                        }
                    }
                }
            }
        }

        // Without names (or names Keep doesn't know): the first column of dates, then the first of words.
        if ($columns['date'] === null) {
            foreach ($names as $name) {
                $cells = array_filter($column($name), static fn (string $c): bool => $c !== '');
                if (! in_array($name, $taken, true) && $cells !== [] && count(array_filter($cells, DateFormat::anyReads(...))) / count($cells) >= 0.8) {
                    $columns['date'] = $taken[] = $name;
                    break;
                }
            }
        }
        if ($columns['action'] === null) {
            foreach ($names as $name) {
                $cells = array_filter($column($name), static fn (string $c): bool => $c !== '');
                if (! in_array($name, $taken, true) && $cells !== [] && count(array_filter($cells, static fn (string $c): bool => self::kindOf($c, AccountKind::CryptoExchange) !== null)) / count($cells) >= 0.5) {
                    $columns['action'] = $taken[] = $name;
                    break;
                }
            }
        }

        [$format, $dateReason] = $columns['date'] === null ? [DateFormat::YearMonthDay, null] : DateFormat::guess($column($columns['date']), $currency);
        $numbers = [];
        foreach (['quantity', 'price', 'amount', 'value', 'fee', 'fee_value'] as $role) {
            $numbers = array_merge($numbers, $column($columns[$role]));
        }
        $mark = Numbers::decimalMark($numbers);

        // The actions: those remembered for the account first, then Keep's words.
        $actions = [];
        $unknown = [];
        $remembered = array_combine(array_map(ActivityMapping::actionKey(...), array_keys($remembered)), array_values($remembered)) ?: [];

        foreach (array_unique($column($columns['action'])) as $action) {
            if ($action === '' || isset($actions[$action])) {
                continue;
            }

            $kindOf = $remembered[ActivityMapping::actionKey($action)] ?? self::kindOf($action, $kind);

            if ($kindOf === null) {
                $unknown[] = $action;
                $actions[$action] = '';
            } else {
                $actions[$action] = $kindOf;
            }
        }

        // Which way a sale's quantity is signed: as most of the file's outgoing rows have it.
        $minus = 0;
        $plus = 0;
        foreach ($columns['action'] === null ? [] : $rows as $cells) {
            $action = trim((string) ($cells[$index[$columns['action']]] ?? ''));
            $quantity = $columns['quantity'] === null ? '' : trim((string) ($cells[$index[$columns['quantity']]] ?? ''));

            if (in_array($actions[$action] ?? '', ActivityMapping::OUT_KINDS, true) && $quantity !== '') {
                [$number] = Numbers::read($quantity, $mark);
                if ($number !== null && ! $number->isZero()) {
                    $number->isNegative() ? $minus++ : $plus++;
                }
            }
        }

        return [
            'columns' => $columns,
            'date_format' => $format,
            'date_reason' => $dateReason,
            'decimal_mark' => $mark,
            'sign' => $plus > $minus ? ActivityMapping::PLUS : ActivityMapping::MINUS,
            'actions' => $actions,
            'unknown' => $unknown,
            'reason' => $hasHeader
                ? 'Keep guessed each column from its name, and each action from the words it knows. Check them against the file\'s first rows.'
                : 'This file has no column names, so Keep guessed the date and the action from what they hold. Choose the other columns against the file\'s first rows.',
        ];
    }

    /** The kind an action word is, or null when Keep doesn't know it. */
    public static function kindOf(string $action, AccountKind $kind): ?string
    {
        $key = ActivityMapping::actionKey($action);
        $crypto = in_array($kind, [AccountKind::CryptoExchange, AccountKind::CryptoWallet], true);

        return self::ACTIONS[$key] ?? ($crypto ? (self::CRYPTO_ACTIONS[$key] ?? null) : null);
    }
}
