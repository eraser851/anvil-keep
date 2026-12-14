<?php

namespace App\Invest\ActivityFiles;

use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\DateFormat;
use App\Support\KeepException;

/**
 * How one investment account's activity file is read (Keep 0.5, plan section
 * G and step 10): which column holds what, the date format and decimal mark,
 * which way a sale's quantity is signed in the file, what each of the file's
 * actions is in Keep, the category a stand-alone fee takes, and the account a
 * transfer goes to or comes from. Remembered per account
 * (App\Invest\ActivityFiles\ActivityMappings, the investment_mappings table),
 * so the next file with the same columns goes straight to the review.
 *
 * Columns are named by the file's column names ("Column 1"... for a file
 * without them). The date and the action are needed, and the amount (the
 * cash, as a brokerage's file gives it) or the dollar value (before any fee,
 * as an exchange's file gives it), or both. A refusal names the field it is
 * about (MappingException).
 *
 * The action decides what a row is; the sign only says which rows the review
 * flags as "sign flipped" (plan section G: "signs read either way").
 */
final class ActivityMapping
{
    /** What a column can hold, in the order the columns step lists them, with its label. */
    public const ROLES = [
        'date' => 'Date',
        'action' => 'Action',
        'symbol' => 'Symbol or coin',
        'description' => 'Description',
        'quantity' => 'Quantity',
        'price' => 'Price',
        'amount' => 'Amount (the cash)',
        'value' => 'Dollar value',
        'fee' => 'Fee in dollars',
        'id' => 'The file\'s own ID',
        'fee_symbol' => 'Fee coin',
        'fee_quantity' => 'Fee quantity',
        'fee_value' => 'Fee\'s dollar value',
        'other_symbol' => 'Coin got, in a trade',
        'other_quantity' => 'Quantity got, in a trade',
    ];

    /** The columns for crypto files, shown apart on the columns step. */
    public const CRYPTO_ROLES = ['id', 'fee_symbol', 'fee_quantity', 'fee_value', 'other_symbol', 'other_quantity'];

    /** The kinds a file's action can become, in the order the actions step offers them (mockup YM28). */
    public const KINDS = ['buy', 'sell', 'dividend', 'reinvested_dividend', 'interest', 'fee', 'cash_in_lieu', 'received', 'trade', 'transfer_out', 'transfer_in'];

    /** The kinds whose quantity goes out of the account: minus in a file whose sales are minus. */
    public const OUT_KINDS = ['sell', 'trade', 'transfer_out', 'cash_in_lieu'];

    /** In this file, a sale's quantity is minus ("-5 for 5 sold"), or plus. */
    public const MINUS = 'minus';

    public const PLUS = 'plus';

    /**
     * @param  list<string>  $names  the file's column names, in order
     * @param  array<string, string|null>  $columns  role => column name (or null)
     * @param  array<string, string>  $actions  the file's action => a kind of KINDS, or "" for "not imported"
     */
    public function __construct(
        public readonly array $names,
        public readonly bool $hasHeader,
        public readonly array $columns,
        public readonly DateFormat $dateFormat = DateFormat::YearMonthDay,
        public readonly string $decimalMark = '.',
        public readonly string $sign = self::MINUS,
        public readonly array $actions = [],
        public readonly ?int $feeCategoryId = null,
        public readonly ?int $transferAccountId = null,
    ) {
        foreach (array_keys($columns) as $role) {
            if (! array_key_exists($role, self::ROLES)) {
                throw new KeepException("An activity file has no \"{$role}\" column.");
            }
        }

        foreach (['date' => 'date', 'action' => 'action'] as $role => $what) {
            if (($columns[$role] ?? null) === null || ! in_array($columns[$role], $names, true)) {
                throw new MappingException($role, "Choose the {$what} column.");
            }
        }

        foreach ($columns as $role => $column) {
            if ($column !== null && ! in_array($column, $names, true)) {
                throw new MappingException($role, sprintf('Choose the %s column: "%s" is not a column of this file.', mb_strtolower(self::ROLES[$role]), $column));
            }
        }

        if (($columns['amount'] ?? null) === null && ($columns['value'] ?? null) === null) {
            throw new MappingException('amount', 'Choose the amount column, the dollar value column, or both.');
        }

        $used = array_values(array_filter($columns, static fn (?string $c): bool => $c !== null));

        foreach (array_count_values($used) as $column => $times) {
            if ($times > 1) {
                $role = array_search($column, array_reverse($columns, true), true);

                throw new MappingException((string) $role, sprintf('"%s" is chosen twice. Each column can hold one thing: choose a different column for each.', $column));
            }
        }

        if (! in_array($decimalMark, ['.', ','], true)) {
            throw new KeepException('The decimal mark is a point or a comma.');
        }

        if (! in_array($sign, [self::MINUS, self::PLUS], true)) {
            throw new MappingException('sign', 'Choose how a sale\'s quantity is written in this file.');
        }

        foreach ($actions as $action => $kind) {
            if ($kind !== '' && ! in_array($kind, self::KINDS, true)) {
                throw new MappingException('actions', sprintf('Choose what "%s" is in Keep, or "Not imported".', $action));
            }
        }
    }

    /** The column holding a role, or null. */
    public function column(string $role): ?string
    {
        return $this->columns[$role] ?? null;
    }

    /**
     * What a file's action is: a kind, "" when it is chosen not to be
     * imported, or null when this account has never seen it (an unknown
     * action, listed and not imported). Matched without regard to capitals or
     * spaces around it.
     */
    public function kindFor(string $action): ?string
    {
        $wanted = self::actionKey($action);

        foreach ($this->actions as $known => $kind) {
            if (self::actionKey((string) $known) === $wanted) {
                return $kind;
            }
        }

        return null;
    }

    /** An action as it is matched: trimmed, in lower case, inner spaces made one. */
    public static function actionKey(string $action): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $action)));
    }

    /** The key a file's columns are recognized by: its column names, in any order. */
    public function key(): string
    {
        return CsvColumns::keyOf($this->names, $this->hasHeader);
    }

    /** The same mapping for a file with these columns, or null when it does not fit them. */
    public function forColumns(array $names, bool $hasHeader): ?self
    {
        if (CsvColumns::keyOf($names, $hasHeader) !== $this->key()) {
            return null;
        }

        $columns = [];

        foreach ($this->columns as $role => $column) {
            $columns[$role] = null;

            foreach ($names as $name) {
                if ($column !== null && mb_strtolower($name) === mb_strtolower($column)) {
                    $columns[$role] = $name;
                }
            }
        }

        try {
            return new self($names, $hasHeader, $columns, $this->dateFormat, $this->decimalMark, $this->sign, $this->actions, $this->feeCategoryId, $this->transferAccountId);
        } catch (KeepException) {
            return null;
        }
    }

    /** The same mapping with other actions, a fee category and a transfer account. */
    public function with(array $actions, ?int $feeCategoryId, ?int $transferAccountId, ?string $sign = null): self
    {
        return new self($this->names, $this->hasHeader, $this->columns, $this->dateFormat, $this->decimalMark, $sign ?? $this->sign, $actions, $feeCategoryId, $transferAccountId);
    }

    /** What a column is read as ("Date", "Amount (the cash)"...), or null when it isn't read. */
    public function roleOf(string $name): ?string
    {
        $role = array_search($name, $this->columns, true);

        return $role === false ? null : self::ROLES[$role];
    }

    /** Whether any action becomes a transfer (which then needs the other account). */
    public function hasTransfers(): bool
    {
        return array_intersect($this->actions, ['transfer_out', 'transfer_in']) !== [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'names' => $this->names,
            'has_header' => $this->hasHeader,
            'columns' => $this->columns,
            'date_format' => $this->dateFormat->value,
            'decimal_mark' => $this->decimalMark,
            'sign' => $this->sign,
            'actions' => $this->actions,
            'fee_category_id' => $this->feeCategoryId,
            'transfer_account_id' => $this->transferAccountId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $columns = [];

        foreach ((array) ($data['columns'] ?? []) as $role => $column) {
            $columns[(string) $role] = $column === null || $column === '' ? null : (string) $column;
        }

        $actions = [];

        foreach ((array) ($data['actions'] ?? []) as $action => $kind) {
            $actions[(string) $action] = (string) $kind;
        }

        return new self(
            array_values(array_map('strval', (array) ($data['names'] ?? []))),
            (bool) ($data['has_header'] ?? true),
            $columns,
            DateFormat::tryFrom((string) ($data['date_format'] ?? '')) ?? DateFormat::YearMonthDay,
            (string) ($data['decimal_mark'] ?? '.'),
            ($data['sign'] ?? null) === self::PLUS ? self::PLUS : self::MINUS,
            $actions,
            isset($data['fee_category_id']) && is_numeric($data['fee_category_id']) ? (int) $data['fee_category_id'] : null,
            isset($data['transfer_account_id']) && is_numeric($data['transfer_account_id']) ? (int) $data['transfer_account_id'] : null,
        );
    }
}
