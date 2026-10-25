<?php

namespace App\Imports\Csv;

use App\Imports\StatementRow;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;

/**
 * Reads a CSV file's data rows with a mapping, one statement row each.
 *
 * Every row keeps its row number (the column names are row 1, as in a
 * spreadsheet). A row that cannot be read keeps its place with the reason:
 * a date that is not a real date, or not in the file's format; no amount, or
 * an amount in both the money out and the money in column; an amount that is
 * not a number, or is zero. A row with no description gets the memo as its
 * payee, or "(no description)".
 */
final class CsvRows
{
    /**
     * @return list<StatementRow>
     */
    public static function read(CsvFile $file, CsvColumns $columns): array
    {
        $index = array_flip($file->columnNames());
        $rows = [];

        foreach ($file->dataRows() as $number => $cells) {
            $cell = static fn (?string $column): string => $column === null ? '' : trim((string) ($cells[$index[$column]] ?? ''));
            $raw = [];

            foreach ($file->columnNames() as $i => $name) {
                $raw[$name] = (string) ($cells[$i] ?? '');
            }

            $rawText = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $text = trim((string) preg_replace('/\s+/u', ' ', $cell($columns->payee)));
            $memo = $columns->memo === null ? null : ($cell($columns->memo) === '' ? null : $cell($columns->memo));

            if ($text === '' && $memo !== null) {
                [$text, $memo] = [$memo, null];
            }

            $text = $text === '' ? '(no description)' : $text;

            [$date, $problem] = self::date($cell($columns->date), $columns->dateFormat);

            if ($problem === null) {
                [$amount, $problem] = self::amount($columns, $cell);
            } else {
                $amount = null;
            }

            $rows[] = new StatementRow($number, $date, $amount, $text, $memo, null, $rawText, $problem);
        }

        return $rows;
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function date(string $text, DateFormat $format): array
    {
        if ($text === '') {
            return [null, 'There is no date.'];
        }

        [$date, $shaped] = $format->read($text);

        if ($date !== null) {
            return [$date, null];
        }

        if ($shaped) {
            return [null, "The date {$text} is not a real date."];
        }

        return [null, "\"{$text}\" is not a date written as {$format->value}, like the other dates."];
    }

    /**
     * @param  callable(?string): string  $cell
     * @return array{0: Money|null, 1: string|null}
     */
    private static function amount(CsvColumns $columns, callable $cell): array
    {
        try {
            if ($columns->amountStyle === CsvColumns::TWO) {
                $out = self::amountIn($cell($columns->out), $columns->decimalMark);
                $in = self::amountIn($cell($columns->in), $columns->decimalMark);

                if ($out === null && $in === null) {
                    return [null, "Neither {$columns->out} nor {$columns->in} has an amount."];
                }

                if ($out !== null && $in !== null) {
                    return [null, "Both {$columns->out} and {$columns->in} have an amount, so it is not clear which way the money went."];
                }

                return [$out !== null ? $out->abs()->negated() : $in->abs(), null];
            }

            $text = $cell($columns->amount);

            if ($text === '') {
                return [null, "There is no amount in {$columns->amount}."];
            }

            $amount = AmountParser::parse($text, $columns->decimalMark);

            if ($amount->isZero()) {
                return [null, 'The amount is '.$amount->plain().', so it changes nothing.'];
            }

            return [$columns->amountStyle === CsvColumns::MINUS_IN ? $amount->negated() : $amount, null];
        } catch (AmountException $e) {
            return [null, $e->getMessage()];
        }
    }

    /** An amount from a money out or money in cell; empty and zero cells hold none. */
    private static function amountIn(string $text, string $decimalMark): ?Money
    {
        if ($text === '') {
            return null;
        }

        $amount = AmountParser::parse($text, $decimalMark);

        return $amount->isZero() ? null : $amount;
    }
}
