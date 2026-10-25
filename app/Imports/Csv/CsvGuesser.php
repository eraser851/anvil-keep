<?php

namespace App\Imports\Csv;

use App\Accounts\AccountKind;
use App\Money\AmountParser;
use App\Support\KeepException;

/**
 * Guesses which column of a CSV file holds the date, payee, memo and
 * amounts, from the column names when the file has them and from what the
 * cells hold when it does not; then guesses the date format (KM7) and how
 * amounts are signed.
 *
 * The guess is only a start: the column step shows it, with the reasons,
 * beside the file's first rows as they are and as Keep reads them.
 */
final class CsvGuesser
{
    private const DATE = ['transaction date', 'trans date', 'trans. date', 'date', 'posted date', 'posting date', 'post date', 'date posted', 'transaction posted date'];

    private const PAYEE = ['description', 'payee', 'merchant', 'merchant name', 'name', 'details', 'transaction description', 'narrative', 'description 1', 'transaction'];

    private const MEMO = ['memo', 'notes', 'note', 'reference', 'extended description', 'additional info', 'description 2', 'details 2'];

    private const AMOUNT = ['amount', 'transaction amount', 'amount (usd)', 'amount usd', 'value', 'net amount'];

    private const OUT = ['debit', 'debits', 'withdrawal', 'withdrawals', 'money out', 'paid out', 'debit amount', 'charge', 'charges', 'outflow', 'amount debit'];

    private const IN = ['credit', 'credits', 'deposit', 'deposits', 'money in', 'paid in', 'credit amount', 'payment', 'payments', 'inflow', 'amount credit'];

    public function guess(CsvFile $file, ?AccountKind $kind, string $currency): CsvGuess
    {
        $names = $file->columnNames();
        $hasHeader = $file->headerRow() !== null;
        $rows = $file->dataRows();

        if ($rows === []) {
            throw new KeepException('This file has no rows of transactions in it.');
        }

        $column = static fn (int $i): array => array_map(static fn (array $cells): string => (string) ($cells[$i] ?? ''), array_values($rows));

        if ($hasHeader) {
            $date = $this->byName($names, self::DATE);
            $payee = $this->byName($names, self::PAYEE);
            $memo = $this->byName($names, self::MEMO, [$payee]);
            $out = $this->byName($names, self::OUT);
            $in = $this->byName($names, self::IN);
            $amount = $this->byName($names, self::AMOUNT);
            $columnsReason = 'Keep guessed each column from its name. Check each one against the preview.';
        } else {
            [$date, $payee, $memo, $amount, $out, $in] = [null, null, null, null, null, null];
            $columnsReason = 'This file has no column names, so Keep guessed each column from what it holds. Check each one against the preview.';
        }

        // By content, for whatever the names did not settle.
        $dateShare = [];
        $amountShare = [];
        $textLength = [];

        foreach ($names as $i => $name) {
            $cells = array_values(array_filter($column($i), static fn (string $c): bool => $c !== ''));
            $count = max(1, count($cells));
            $dateShare[$name] = count(array_filter($cells, static fn (string $c): bool => DateFormat::anyReads($c))) / $count;
            $amountShare[$name] = count(array_filter($cells, static fn (string $c): bool => preg_match('/\d/', $c) === 1 && AmountParser::isAmount($c))) / $count;
            $textLength[$name] = $cells === [] ? 0 : array_sum(array_map('mb_strlen', $cells)) / $count;
        }

        $date ??= $this->highest($dateShare, [], 0.5);

        if ($date === null) {
            throw new KeepException('Keep could not find a column of dates in this file. Choose the date column.');
        }

        if ($out === null || $in === null) {
            [$out, $in] = [null, null];
        }

        if ($amount === null && $out === null) {
            $numeric = array_keys(array_filter($amountShare, static fn (float $share, string $name): bool => $share >= 0.8 && $name !== $date, ARRAY_FILTER_USE_BOTH));
            $amount = $numeric[0] ?? null;
        }

        if ($payee === null) {
            $candidates = array_filter($textLength, static fn (float $length, string $name): bool => ! in_array($name, [$date, $amount, $out, $in], true) && $amountShare[$name] < 0.5 && $dateShare[$name] < 0.5, ARRAY_FILTER_USE_BOTH);
            arsort($candidates);
            $payee = array_key_first($candidates);
        }

        if ($payee === null) {
            throw new KeepException('Keep could not find a column that describes each transaction. Choose the payee column.');
        }

        // How amounts are signed.
        if ($out !== null && $in !== null) {
            $style = CsvColumns::TWO;
            $amountReason = "The file has a {$out} column for money out and a {$in} column for money in.";
            $amountCells = array_merge($column(array_search($out, $names, true)), $column(array_search($in, $names, true)));
        } elseif ($amount !== null) {
            $amountCells = $column(array_search($amount, $names, true));
            $signs = $this->signs($amountCells);

            if ($kind === AccountKind::Credit && $signs['plus'] > $signs['minus']) {
                $style = CsvColumns::MINUS_IN;
                $amountReason = "One {$amount} column, and most of its amounts are plus amounts, the way card statements that show purchases as plus amounts write them. Keep reads a minus amount there as money in.";
            } else {
                $style = CsvColumns::MINUS_OUT;
                $amountReason = "One {$amount} column: a minus amount is money out.";
            }
        } else {
            throw new KeepException('Keep could not find a column of amounts in this file. Choose the amount column, or the money out and money in columns.');
        }

        $decimalMark = $this->decimalMark($amountCells);
        [$format, $dateReason] = DateFormat::guess($column(array_search($date, $names, true)), $currency);

        return new CsvGuess(
            new CsvColumns($names, $hasHeader, $date, $format, $payee, $memo, $style, $style === CsvColumns::TWO ? null : $amount, $out, $in, $decimalMark),
            $dateReason,
            $amountReason,
            $columnsReason,
        );
    }

    /**
     * The first column whose name is in the list, trying the list in order.
     *
     * @param  list<string>  $names
     * @param  list<string>  $wanted
     * @param  list<string|null>  $not
     */
    private function byName(array $names, array $wanted, array $not = []): ?string
    {
        $normal = static fn (string $n): string => trim((string) preg_replace('/\s+/', ' ', mb_strtolower(str_replace(['_', '-'], ' ', $n))));

        foreach ($wanted as $want) {
            foreach ($names as $name) {
                if ($normal($name) === $want && ! in_array($name, $not, true)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, float>  $shares
     * @param  list<string|null>  $not
     */
    private function highest(array $shares, array $not, float $atLeast): ?string
    {
        $best = null;

        foreach ($shares as $name => $share) {
            if ($share >= $atLeast && ! in_array($name, $not, true) && ($best === null || $share > $shares[$best])) {
                $best = $name;
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $cells
     * @return array{plus: int, minus: int}
     */
    private function signs(array $cells): array
    {
        $plus = 0;
        $minus = 0;

        foreach ($cells as $cell) {
            if (! AmountParser::isAmount($cell)) {
                continue;
            }

            $amount = AmountParser::parse($cell);
            $amount->isPositive() ? $plus++ : ($amount->isNegative() ? $minus++ : null);
        }

        return ['plus' => $plus, 'minus' => $minus];
    }

    /**
     * A decimal comma when the amounts end in ",dd" and none in ".dd".
     *
     * @param  list<string>  $cells
     */
    private function decimalMark(array $cells): string
    {
        $comma = 0;
        $point = 0;

        foreach ($cells as $cell) {
            $comma += preg_match('/,\d{1,2}\s*\)?-?$/', $cell) === 1 ? 1 : 0;
            $point += preg_match('/\.\d{1,2}\s*\)?-?$/', $cell) === 1 ? 1 : 0;
        }

        return $comma > 0 && $point === 0 ? ',' : '.';
    }
}
