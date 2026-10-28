<?php

namespace App\Payees;

/**
 * Tidy payee names (Keep 0.2, plan decision V5, mockup question VM14): the
 * bank's text cleaned into a name a person would write.
 *
 * "COSTCO WHSE #0123 SAN LEANDRO CA" becomes "Costco Whse". In order:
 *
 * 1. a card processor's prefix goes ("SQ *", "TST*"), and so do words a bank
 *    puts first ("POS PURCHASE", "ACH DEBIT", "CHECKCARD");
 * 2. the reference after a "*" goes ("AMAZON MKTPL*2B7Q43KL0");
 * 3. phone numbers go;
 * 4. store and terminal numbers go: a word starting with "#", a number of
 *    four digits or more (with "STORE", "CARD" or "ID" just before it), a
 *    masked card number, a date. A check's number stays ("CHECK 1032"), and
 *    so does a short number that is part of a name ("AMC BAY STREET 16");
 * 5. trailing payment words go (PMT, PPD, WEB, ONLINE, PAYMENT, PAYMENTS,
 *    DRAFT, RETURN, REFUND);
 * 6. a trailing state goes when a city or a removed number is just before
 *    it, and a trailing city goes (from a list of cities);
 * 7. words are capitalized, with a short list kept in capitals (PG&E, CVS,
 *    YMCA...). Text that already has small letters keeps its own capitals.
 *
 * The bank's text is always kept beside the tidy name (bank_text).
 */
final class TidyNames
{
    /** What is left where a number or a phone number was taken out. */
    private const GAP = "\u{0}";

    private const PAYMENT_WORDS = ['PMT', 'PPD', 'WEB', 'ONLINE', 'PAYMENT', 'PAYMENTS', 'DRAFT', 'RETURN', 'REFUND'];

    /** Words that go with the number after them. */
    private const NUMBER_WORDS = ['STORE', 'STR', 'TERMINAL', 'TERM', 'CARD', 'ID', 'NO', 'NUM'];

    /** Words after which a number is kept. */
    private const KEEP_NUMBER_AFTER = ['CHECK', 'CHK', 'CHEQUE'];

    private const UPPER = ['PG&E', 'EBMUD', 'CVS', 'AMC', 'REI', 'IKEA', 'ATM', 'CU', 'CC', 'HSA', 'YMCA', 'IRS', 'DMV', 'USA', 'CA', 'AT&T', 'UPS', 'USPS', 'BP', 'HBO', 'KFC'];

    private const STATES = [
        'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD',
        'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD',
        'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
    ];

    /** Cities a bank's text often ends with, as the bank writes them. */
    private const CITIES = [
        'ALBUQUERQUE', 'ANAHEIM', 'ANCHORAGE', 'ARLINGTON', 'ATLANTA', 'AUSTIN', 'BALTIMORE', 'BERKELEY', 'BOISE', 'BOSTON',
        'BROOKLYN', 'BUFFALO', 'CHARLOTTE', 'CHICAGO', 'CINCINNATI', 'CLEVELAND', 'COLUMBUS', 'DALLAS', 'DENVER', 'DETROIT',
        'EL PASO', 'EMERYVILLE', 'FORT WORTH', 'FREMONT', 'FRESNO', 'HAYWARD', 'HONOLULU', 'HOUSTON', 'INDIANAPOLIS',
        'JACKSONVILLE', 'KANSAS CITY', 'LAS VEGAS', 'LONG BEACH', 'LOS ANGELES', 'LOS GATOS', 'LOUISVILLE', 'MADISON', 'MEMPHIS',
        'MESA', 'MIAMI', 'MILWAUKEE', 'MINNEAPOLIS', 'NASHVILLE', 'NEW ORLEANS', 'NEW YORK', 'NEWARK', 'OAKLAND', 'OKLAHOMA CITY',
        'OMAHA', 'ORLANDO', 'PALO ALTO', 'PHILADELPHIA', 'PHOENIX', 'PITTSBURGH', 'PORTLAND', 'RALEIGH', 'RICHMOND', 'SACRAMENTO',
        'SALT LAKE CITY', 'SAN ANTONIO', 'SAN DIEGO', 'SAN FRANCISCO', 'SAN JOSE', 'SAN LEANDRO', 'SAN MATEO', 'SANTA CLARA',
        'SANTA MONICA', 'SEATTLE', 'ST LOUIS', 'ST PAUL', 'ST. LOUIS', 'ST. PAUL', 'TACOMA', 'TAMPA', 'TUCSON', 'TULSA', 'WALNUT CREEK',
        'WASHINGTON',
    ];

    public static function tidy(string $bankText): string
    {
        $original = trim((string) preg_replace('/\s+/u', ' ', $bankText));

        if ($original === '') {
            return '';
        }

        $text = mb_strtoupper($original);

        // 1. A processor's prefix, and words a bank puts first.
        $text = (string) preg_replace('/^(SQ|TST)\s?\*\s*/', '', $text);
        $text = (string) preg_replace('/^(POS PURCHASE|POS DEBIT|ACH DEBIT|ACH CREDIT|DEBIT CARD PURCHASE|CHECKCARD|PURCHASE AUTHORIZED ON \d{1,2}\/\d{1,2})\s+/', '', $text);

        // 2. The reference after a "*".
        if (str_contains($text, '*')) {
            $before = trim(strstr($text, '*', true));
            $text = $before !== '' ? $before : trim(substr($text, strpos($text, '*') + 1));
        }

        // 3. Phone numbers.
        $text = (string) preg_replace('/\(?\b\d{3}\)?[-. ]\d{3}[-. ]?\d{4}\b/', ' '.self::GAP.' ', $text);

        // 4. Store and terminal numbers, card numbers, dates.
        $tokens = [];

        foreach (preg_split('/\s+/', trim($text)) ?: [] as $token) {
            if ($token === '') {
                continue;
            }

            $previous = $tokens === [] ? null : $tokens[array_key_last($tokens)];
            $longNumber = preg_match('/^\d{4,}$/', $token) === 1 && ! in_array($previous, self::KEEP_NUMBER_AFTER, true);

            if (str_starts_with($token, '#') || $longNumber || preg_match('/^X{2,}\d+$/', $token) === 1 || preg_match('/^\d{1,2}\/\d{1,2}(\/\d{2,4})?$/', $token) === 1) {
                if ($longNumber && $previous !== null && in_array($previous, self::NUMBER_WORDS, true) && count($tokens) > 1) {
                    array_pop($tokens);
                }

                $tokens[] = self::GAP;

                continue;
            }

            $tokens[] = $token;
        }

        // 5. Trailing payment words (after any number at the end).
        $tokens = self::dropTrailingGaps($tokens);

        while (count(self::words($tokens)) > 1 && in_array($tokens[array_key_last($tokens)], self::PAYMENT_WORDS, true)) {
            array_pop($tokens);
            $tokens = self::dropTrailingGaps($tokens);
        }

        // 6. A trailing state, then a trailing city.
        $last = $tokens === [] ? null : $tokens[array_key_last($tokens)];

        if ($last !== null && in_array($last, self::STATES, true) && count(self::words($tokens)) > 1) {
            $before = array_slice($tokens, 0, -1);

            if (($before !== [] && $before[array_key_last($before)] === self::GAP) || self::cityAtEnd($before) > 0) {
                $tokens = self::dropTrailingGaps($before);
            }
        }

        $city = self::cityAtEnd($tokens);

        if ($city > 0 && count(self::words($tokens)) > $city) {
            $tokens = self::dropTrailingGaps(array_slice($tokens, 0, -$city));
        }

        $words = self::words($tokens);

        if ($words === []) {
            return self::capitalize(preg_split('/\s+/', $original) ?: [], $original);
        }

        return self::capitalize($words, $original);
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private static function dropTrailingGaps(array $tokens): array
    {
        while ($tokens !== [] && $tokens[array_key_last($tokens)] === self::GAP) {
            array_pop($tokens);
        }

        return array_values($tokens);
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private static function words(array $tokens): array
    {
        return array_values(array_filter($tokens, static fn (string $t): bool => $t !== self::GAP));
    }

    /**
     * How many words at the end name a city (0 if none).
     *
     * @param  list<string>  $tokens
     */
    private static function cityAtEnd(array $tokens): int
    {
        for ($n = 3; $n >= 1; $n--) {
            if (count($tokens) < $n) {
                continue;
            }

            $tail = array_slice($tokens, -$n);

            if (! in_array(self::GAP, $tail, true) && in_array(implode(' ', $tail), self::CITIES, true)) {
                return $n;
            }
        }

        return 0;
    }

    /**
     * Words capitalized ("Costco Whse"), unless the bank wrote small letters
     * itself, in which case its own capitals stay.
     *
     * @param  list<string>  $words
     */
    private static function capitalize(array $words, string $original): string
    {
        if (preg_match('/\p{Ll}/u', $original) === 1) {
            // Find the same words in the original, with its own capitals.
            $kept = [];
            $source = preg_split('/\s+/', $original) ?: [];
            $i = 0;

            foreach ($words as $word) {
                for (; $i < count($source); $i++) {
                    if (mb_strtoupper($source[$i]) === $word) {
                        $kept[] = $source[$i++];

                        continue 2;
                    }
                }

                $kept[] = $word;
            }

            return implode(' ', $kept);
        }

        // Each part between "/" and "-" starts with a capital ("Apple.com/Bill", "On-Line"),
        // except the words kept in capitals ("CVS/Pharmacy").
        return implode(' ', array_map(static fn (string $word): string => (string) preg_replace_callback(
            '/[^\/-]+/u',
            static fn (array $m): string => in_array($m[0], self::UPPER, true) ? $m[0] : mb_strtoupper(mb_substr($m[0], 0, 1)).mb_strtolower(mb_substr($m[0], 1)),
            $word,
        ), $words));
    }
}
