<?php

namespace App\Imports;

use App\Imports\Ofx\OfxAccountRef;
use App\Models\ImportRow;
use App\Support\Show;

/**
 * How the import pages name what a file holds: "Credit card ending 7741",
 * "Savings ending 1186", and a row of a file as it was written.
 */
final class StatementWords
{
    /** "Credit card", "Savings", "Checking", "Bank account". */
    public static function kind(?OfxAccountRef $ref): string
    {
        if ($ref === null) {
            return 'Account';
        }

        if ($ref->statementKind === OfxAccountRef::CARD) {
            return 'Credit card';
        }

        return match (strtoupper((string) $ref->accountType)) {
            'CHECKING' => 'Checking',
            'SAVINGS' => 'Savings',
            'MONEYMRKT' => 'Money market',
            'CREDITLINE' => 'Line of credit',
            'CD' => 'Certificate of deposit',
            default => 'Bank account',
        };
    }

    /** "Credit card ending 7741". */
    public static function account(?OfxAccountRef $ref): string
    {
        $lastFour = $ref?->lastFour();

        return self::kind($ref).($lastFour === null ? '' : ' ending '.$lastFour);
    }

    /** "institution 5571, account ending 7741". */
    public static function ids(?OfxAccountRef $ref): string
    {
        if ($ref === null) {
            return '';
        }

        $parts = [];

        if ($ref->institutionId !== null && $ref->institutionId !== '') {
            $parts[] = 'institution '.$ref->institutionId;
        }

        $parts[] = 'account ending '.($ref->lastFour() ?? '(no number)');

        return implode(', ', $parts);
    }

    /**
     * What the file says on a row: the cells that hold something, for a CSV
     * file ("10/19/2026 · CHECK 1043"), or the date and the text for an OFX file.
     *
     * @param  string|null  $raw  the row as the file had it (StatementRow::$raw)
     */
    public static function raw(?string $raw, ?string $date = null, ?string $text = null): string
    {
        $cells = $raw === null ? null : json_decode($raw, true);

        if (is_array($cells) && $cells !== [] && array_is_list($cells) === false) {
            $parts = array_values(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $cells), static fn (string $value): bool => $value !== ''));

            return implode(' · ', array_slice($parts, 0, 8));
        }

        return trim(implode(' · ', array_filter([$date === null ? null : Show::shortDay($date), $text])));
    }

    /** What a saved row of an import says, for the result page. */
    public static function row(ImportRow $row): string
    {
        return self::raw($row->raw, $row->date?->format('Y-m-d'), $row->bank_text);
    }
}
