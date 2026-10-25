<?php

namespace App\Imports\Ofx;

/**
 * Reads OFX dates: "20261003", "20261003120000", "20261003120000.000",
 * "20261003120000.000[-5:EST]", "20261003000000[+5.30:IST]", "20261003[0:GMT]".
 *
 * The day Keep uses is the calendar day as the bank wrote it, in the bank's
 * own time zone: the zone in brackets says where that day is, so it is
 * checked but not used to move the date. Turning a bank's midnight into
 * another zone would move transactions to the day before, which no
 * statement shows. A zone that cannot be read is ignored, with a note.
 */
final class OfxDate
{
    /**
     * @return array{0: string|null, 1: string|null} the day (YYYY-MM-DD), or null with the reason
     */
    public static function parse(?string $text): array
    {
        $text = trim((string) $text);

        if ($text === '') {
            return [null, 'There is no date.'];
        }

        $pattern = '/^(\d{4})(\d{2})(\d{2})(?:(\d{2})(\d{2})(?:(\d{2})(?:[.,]\d{1,6})?)?)?\s*(\[[^\]]*\])?\s*$/';

        if (preg_match($pattern, $text, $m) !== 1) {
            return [null, "The date {$text} is not written the way OFX dates are (YYYYMMDD)."];
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        if (! checkdate($month, $day, $year)) {
            return [null, "The date {$text} is not a real date."];
        }

        $hour = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
        $minute = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 0;
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;

        if ($hour > 23 || $minute > 59 || $second > 60) {
            return [null, "The time in {$text} is not a real time."];
        }

        return [sprintf('%04d-%02d-%02d', $year, $month, $day), null];
    }

    /**
     * Whether a date's time zone, if it has one, can be read: an offset from
     * GMT in hours (whole, or with a fraction like +5.30), and an optional name.
     */
    public static function zoneIsReadable(?string $text): bool
    {
        if (preg_match('/\[([^\]]*)\]/', (string) $text, $m) !== 1) {
            return true;
        }

        if (preg_match('/^\s*([+-]?)(\d{1,2})(?:[.:](\d{1,2}))?\s*(?::\s*[A-Za-z]{1,10})?\s*$/', $m[1], $zone) !== 1) {
            return false;
        }

        $hours = (int) $zone[2];

        return $zone[1] === '-' ? $hours <= 12 : $hours <= 14;
    }
}
