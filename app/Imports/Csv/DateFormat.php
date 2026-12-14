<?php

namespace App\Imports\Csv;

/**
 * The ways CSV files write dates, and the guess of which one a file uses
 * (mockup question KM7).
 *
 * A time after the date ("10/03/2026 12:00:00 AM", "2026-10-03T00:00:00") is
 * ignored. Separators may be "/", "-" or "." in any of the number formats.
 */
enum DateFormat: string
{
    case MonthDayYear = 'MM/DD/YYYY';
    case DayMonthYear = 'DD/MM/YYYY';
    case YearMonthDay = 'YYYY-MM-DD';
    case MonthDayShortYear = 'M/D/YY';
    case DayMonthShortYear = 'D/M/YY';
    case Compact = 'YYYYMMDD';
    case Named = 'Month name';

    /**
     * "MM/DD/YYYY: 10/24/2026", as the column step lists them. Short enough to show whole in
     * the select on a 320 px window (Keep 0.5, step 13: "With the month's name, like ..." was cut).
     */
    public function label(): string
    {
        return match ($this) {
            self::MonthDayYear => 'MM/DD/YYYY: 10/24/2026',
            self::DayMonthYear => 'DD/MM/YYYY: 24/10/2026',
            self::YearMonthDay => 'YYYY-MM-DD: 2026-10-24',
            self::MonthDayShortYear => 'M/D/YY: 10/24/26',
            self::DayMonthShortYear => 'D/M/YY: 24/10/26',
            self::Compact => 'YYYYMMDD: 20261024',
            self::Named => 'Month name: Oct 24, 2026',
        };
    }

    /**
     * Read a date in this format.
     *
     * @return array{0: string|null, 1: bool} the day (YYYY-MM-DD) or null, and whether the text has this format's shape
     */
    public function read(string $text): array
    {
        $text = self::withoutTime($text);
        $numbers = '/^(\d{1,4})[\/\-.](\d{1,2})[\/\-.](\d{1,4})$/';

        [$year, $month, $day] = match ($this) {
            self::MonthDayYear => preg_match($numbers, $text, $m) === 1 && strlen($m[3]) === 4 && strlen($m[1]) <= 2 ? [$m[3], $m[1], $m[2]] : [null, null, null],
            self::DayMonthYear => preg_match($numbers, $text, $m) === 1 && strlen($m[3]) === 4 && strlen($m[1]) <= 2 ? [$m[3], $m[2], $m[1]] : [null, null, null],
            self::YearMonthDay => preg_match($numbers, $text, $m) === 1 && strlen($m[1]) === 4 ? [$m[1], $m[2], $m[3]] : [null, null, null],
            self::MonthDayShortYear => preg_match($numbers, $text, $m) === 1 && strlen($m[3]) === 2 && strlen($m[1]) <= 2 ? ['20'.$m[3], $m[1], $m[2]] : [null, null, null],
            self::DayMonthShortYear => preg_match($numbers, $text, $m) === 1 && strlen($m[3]) === 2 && strlen($m[1]) <= 2 ? ['20'.$m[3], $m[2], $m[1]] : [null, null, null],
            self::Compact => preg_match('/^(\d{4})(\d{2})(\d{2})$/', $text, $m) === 1 ? [$m[1], $m[2], $m[3]] : [null, null, null],
            self::Named => self::named($text),
        };

        if ($year === null) {
            return [null, false];
        }

        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            return [null, true];
        }

        return [sprintf('%04d-%02d-%02d', (int) $year, (int) $month, (int) $day), true];
    }

    /** Whether any format reads the text as a real date. */
    public static function anyReads(string $text): bool
    {
        foreach (self::cases() as $format) {
            if ($format->read($text)[0] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guess the format of a column of dates, with the reason in plain words.
     * A first number above 12 means DD/MM; a four-digit start means
     * YYYY-MM-DD; when every date fits both MM/DD and DD/MM, a US-dollar
     * install reads MM/DD/YYYY and any other reads DD/MM/YYYY.
     *
     * @param  list<string>  $dates  the column's cells, in file order
     * @return array{0: self, 1: string}
     */
    public static function guess(array $dates, string $currency): array
    {
        $dates = array_values(array_filter(array_map('trim', $dates), static fn (string $d): bool => $d !== ''));
        $total = count($dates);
        $counts = [];

        foreach (self::cases() as $format) {
            $counts[$format->value] = count(array_filter($dates, static fn (string $d): bool => $format->read($d)[0] !== null));
        }

        $usual = $currency === 'USD' ? self::MonthDayYear : self::DayMonthYear;
        $best = max($counts);

        if ($total === 0 || $best === 0) {
            return [$usual, 'Keep could not read any date in this column. Choose the format, or another column.'];
        }

        $fits = array_values(array_filter(self::cases(), static fn (self $f): bool => $counts[$f->value] === $best));
        $share = $best === $total ? 'every date' : "{$best} of the {$total} dates";
        $s = $best === $total ? 's' : '';
        $rest = $best === $total ? '' : sprintf(' The other %s listed with the rows that couldn\'t be read.', $total - $best === 1 ? 'one is' : ($total - $best).' are');

        foreach ([[self::MonthDayYear, self::DayMonthYear], [self::MonthDayShortYear, self::DayMonthShortYear]] as [$monthFirst, $dayFirst]) {
            $both = in_array($monthFirst, $fits, true) && in_array($dayFirst, $fits, true);

            if ($both) {
                $chosen = $usual === self::MonthDayYear ? $monthFirst : $dayFirst;
                $other = $chosen === $monthFirst ? $dayFirst : $monthFirst;
                $why = $currency === 'USD' ? 'the way US banks write dates, since this install uses US dollars' : 'the usual way outside the US';

                return [$chosen, "Found in the file: {$share} fit{$s} both {$chosen->value} and {$other->value}, so Keep chose {$chosen->value}, {$why}.{$rest}"];
            }

            foreach ([$monthFirst, $dayFirst] as $format) {
                if ($fits === [$format] || (in_array($format, $fits, true) && ! in_array($format === $monthFirst ? $dayFirst : $monthFirst, $fits, true))) {
                    $proof = self::proof($dates, $format, $format === $monthFirst ? $dayFirst : $monthFirst);

                    if ($proof !== null) {
                        return [$format, "Found in the file: {$share} fit{$s} {$format->value}, and {$proof} can only be read that way.{$rest}"];
                    }
                }
            }
        }

        $chosen = $fits[0];

        return [$chosen, match ($chosen) {
            self::YearMonthDay => "Found in the file: {$share} start{$s} with a four-digit year, like 2026-10-24.{$rest}",
            self::Named => "Found in the file: {$share} name{$s} the month.{$rest}",
            default => "Found in the file: {$share} fit{$s} {$chosen->value}.{$rest}",
        }];
    }

    /**
     * The last date that one format reads and the other does not: the proof
     * that a file writes the month first, or the day first.
     *
     * @param  list<string>  $dates
     */
    private static function proof(array $dates, self $format, self $other): ?string
    {
        $proof = null;

        foreach ($dates as $date) {
            if ($format->read($date)[0] !== null && $other->read($date)[0] === null) {
                $proof = self::withoutTime($date);
            }
        }

        return $proof;
    }

    private static function withoutTime(string $text): string
    {
        $text = trim($text);

        return trim((string) preg_replace('/(?:[T ]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:[AaPp]\.?[Mm]\.?)?\s*(?:Z|[+-]\d{2}:?\d{2})?)$/', '', $text));
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null} */
    private static function named(string $text): array
    {
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

        if (preg_match('/^([A-Za-z]{3,9})\.?[\s\-]+(\d{1,2}),?[\s\-]+(\d{2}|\d{4})$/', $text, $m) === 1) {
            [$name, $day, $year] = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\s\-]+([A-Za-z]{3,9})\.?,?[\s\-]+(\d{2}|\d{4})$/', $text, $m) === 1) {
            [$day, $name, $year] = [$m[1], $m[2], $m[3]];
        } else {
            return [null, null, null];
        }

        $month = $months[strtolower(substr($name, 0, 3))] ?? null;

        if ($month === null) {
            return [null, null, null];
        }

        return [strlen($year) === 2 ? '20'.$year : $year, (string) $month, $day];
    }
}
