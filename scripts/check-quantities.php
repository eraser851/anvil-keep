<?php

declare(strict_types=1);

/*
 * check-quantities.php - checks that no Keep code does arithmetic on a quantity
 * or a price in SQL (Keep 0.5, plan decision Y4).
 *
 * Quantities of securities and coins (up to 18 decimal places) and prices (up to
 * 12) are stored as TEXT in plain decimal form, because SQLite has no exact
 * decimal column. A database that adds, averages, compares or sorts them would
 * work on text or on floating-point numbers: "10" sorts before "9", and
 * 0.1 + 0.2 is not 0.3. All their arithmetic is exact decimals in PHP
 * (App\Money\Quantity and App\Money\Price, over brick/math).
 *
 * The columns: quantity, quantity_original, quantity_open, other_quantity,
 * fee_quantity and price (investment_activities, lot_picks, lots, sale_pieces
 * and security_prices).
 *
 * A line fails when it has:
 *
 *   1. ->sum(), ->avg(), ->average(), ->min(), ->max(), ->increment() or
 *      ->decrement() (and incrementEach, decrementEach) of one of those
 *      columns: in SQL, and on a collection too, where PHP would add them as
 *      floating-point numbers;
 *   2. ->orderBy(), ->orderByDesc(), ->latest(), ->oldest() or ->reorder() by
 *      one of them;
 *   3. ->where(), ->orWhere(), ->having() or ->orHaving() comparing one of them
 *      with <, >, <= or >=, or ->whereBetween() and the like on one of them;
 *   4. raw SQL (DB::raw(), ->selectRaw(), ->whereRaw(), ->orWhereRaw(),
 *      ->havingRaw(), ->orderByRaw(), ->groupByRaw(), DB::select(),
 *      DB::selectOne(), DB::scalar(), DB::statement()) that names one of them;
 *   5. a quoted string with SUM(, AVG(, MIN(, MAX(, TOTAL( or CAST( and one of
 *      them in it.
 *
 * It reads the PHP and Blade files under app/, routes/, resources/views/ and
 * database/ (the shared packages hold no quantity). Tests and vendor code are
 * not read. Comments are left out before a line is looked at; quoted strings
 * are kept, because a column's name is a string. It reads one line at a time;
 * it does not run or understand the code, so a column name held in a variable
 * is not found.
 *
 * To allow one line, put a comment with "quantity-ok:" and the reason on that
 * line or on the line above it:
 *
 *     // quantity-ok: equality only; "0.000000" is how a closed lot is stored
 *     ->where('quantity_open', '<>', $zero)
 *
 * Each allowed line is printed as a NOTE. An allowance with no reason, or one
 * that allows nothing, fails.
 *
 * Usage:   php scripts/check-quantities.php [--root DIR]
 * Output:  one line per problem, a NOTE per allowed line, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 no SQL arithmetic on a quantity or price, 1 at least one, 2 setup or usage error.
 */

const ALLOW_MARK = 'quantity-ok:';

const COLUMNS = '(?:quantity|quantity_original|quantity_open|other_quantity|fee_quantity|price)';

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-quantities.php [--root DIR]\n");
    fwrite($stream, "  --root DIR  check the code under DIR instead of the repository's\n");
    fwrite($stream, "Exit codes: 0 no SQL arithmetic on a quantity or price, 1 at least one, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = null;
    $arguments = array_slice($argv, 1);

    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];

        if ($argument === '-h' || $argument === '--help') {
            usage();

            return 0;
        }

        if ($argument === '--root' && isset($arguments[$i + 1])) {
            $root = $arguments[++$i];

            continue;
        }

        if (str_starts_with($argument, '--root=')) {
            $root = substr($argument, 7);

            continue;
        }

        fwrite(STDERR, "ERROR: unknown argument: {$argument}\n");
        usage(STDERR);

        return 2;
    }

    $real = realpath($root ?? dirname(__DIR__));

    if ($real === false || ! is_dir($real)) {
        fwrite(STDERR, "ERROR: cannot find the folder to check.\n");

        return 2;
    }

    $files = codeFiles($real);

    if ($files === []) {
        fwrite(STDERR, "ERROR: no code found (app/, routes/, resources/views/, database/).\n");

        return 2;
    }

    $problems = 0;
    $allowed = 0;

    foreach ($files as $relative => $path) {
        $text = file_get_contents($path);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$relative}.\n");

            return 2;
        }

        [$found, $notes] = checkFile($relative, str_replace("\r\n", "\n", $text));

        foreach ([...$found, ...$notes] as $line) {
            echo $line."\n";
        }

        $problems += count($found);
        $allowed += count($notes);
    }

    $count = count($files);

    if ($problems > 0) {
        echo sprintf("FAIL: %d line%s with SQL arithmetic on a quantity or price, or an allowance problem, in %d files checked. Work with App\\Money\\Quantity and App\\Money\\Price in PHP instead (see scripts/README.md).\n", $problems, $problems === 1 ? '' : 's', $count);

        return 1;
    }

    echo sprintf("PASS: %d files checked; no SQL arithmetic on a quantity or price (%d allowed with a reason).\n", $count, $allowed);

    return 0;
}

/**
 * The files to read, as relative path (with forward slashes) => full path.
 *
 * @return array<string, string>
 */
function codeFiles(string $root): array
{
    $files = [];

    foreach (['app', 'routes', 'resources/views', 'database'] as $folder) {
        $full = $root.'/'.$folder;

        if (! is_dir($full)) {
            continue;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), '.php')) {
                $files[str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1))] = $item->getPathname();
            }
        }
    }

    ksort($files);

    return $files;
}

/**
 * @return array{0: list<string>, 1: list<string>} the problems, and the notes for allowed lines
 */
function checkFile(string $relative, string $text): array
{
    $original = explode("\n", $text);
    $code = explode("\n", str_ends_with($relative, '.blade.php') ? withoutBladeComments($text) : withoutPhpComments($text));

    $marks = [];

    foreach ($original as $index => $line) {
        $at = strpos($line, ALLOW_MARK);

        if ($at !== false) {
            $marks[$index + 1] = trim(preg_replace('/(--\}\}|\*\/)\s*$/', '', substr($line, $at + strlen(ALLOW_MARK))) ?? '');
        }
    }

    $problems = [];
    $notes = [];
    $used = [];

    foreach ($code as $index => $line) {
        $number = $index + 1;
        $reasons = findings($line);

        if ($reasons === []) {
            continue;
        }

        $mark = null;

        if (isset($marks[$number])) {
            $mark = $number;
        } elseif (isset($marks[$number - 1]) && trim($code[$index - 1] ?? '') === '') {
            $mark = $number - 1;
        }

        if ($mark !== null) {
            $used[$mark] = true;

            if ($marks[$mark] === '') {
                $problems[] = sprintf('%s:%d: "%s" needs a reason after it: %s', $relative, $number, ALLOW_MARK, implode('; ', $reasons));
            } else {
                $notes[] = sprintf('NOTE: %s:%d: allowed: %s', $relative, $number, $marks[$mark]);
            }

            continue;
        }

        $problems[] = sprintf('%s:%d: %s', $relative, $number, implode('; ', $reasons));
    }

    foreach ($marks as $number => $reason) {
        if (! isset($used[$number])) {
            $problems[] = sprintf('%s:%d: "%s" allows nothing: no SQL arithmetic on a quantity or price on this line or the next; take it away', $relative, $number, ALLOW_MARK);
        }
    }

    return [$problems, $notes];
}

/**
 * What is wrong with one line of code (comments already removed).
 *
 * @return list<string>
 */
function findings(string $line): array
{
    $column = '[\'"](?:\w+\.)?'.COLUMNS.'[\'"]';
    $word = '\b'.COLUMNS.'\b';
    $reasons = [];

    if (preg_match('/->\s*(sum|avg|average|min|max|increment|decrement|incrementEach|decrementEach)\s*\(\s*'.$column.'/i', $line, $m) === 1) {
        $reasons[] = 'adds up or changes a quantity or price with ->'.$m[1].'()';
    }

    if (preg_match('/->\s*(orderBy|orderByDesc|latest|oldest|reorder)\s*\(\s*'.$column.'/i', $line, $m) === 1) {
        $reasons[] = 'sorts by a quantity or price as text with ->'.$m[1].'()';
    }

    if (preg_match('/->\s*(where|orWhere|having|orHaving)\s*\(\s*'.$column.'\s*,\s*[\'"](<|>|<=|>=)[\'"]/i', $line, $m) === 1) {
        $reasons[] = 'compares a quantity or price as text with ->'.$m[1].'(... \''.$m[2].'\' ...)';
    }

    if (preg_match('/->\s*(whereBetween|orWhereBetween|whereNotBetween|orWhereNotBetween)\s*\(\s*'.$column.'/i', $line, $m) === 1) {
        $reasons[] = 'compares a quantity or price as text with ->'.$m[1].'()';
    }

    if (preg_match('/(DB::raw|->\s*(?:selectRaw|whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|raw)|DB::(?:select|selectOne|scalar|statement|unprepared))\s*\(/i', $line, $m) === 1
        && preg_match('/'.$word.'/', $line) === 1) {
        $reasons[] = 'names a quantity or price in raw SQL ('.trim($m[1]).')';
    }

    if (preg_match_all('/([\'"])((?:(?!\1).)*)\1/', $line, $strings, PREG_SET_ORDER) > 0) {
        foreach ($strings as $string) {
            if (preg_match('/\b(SUM|AVG|MIN|MAX|TOTAL|CAST)\s*\(/i', $string[2], $f) === 1 && preg_match('/'.$word.'/', $string[2]) === 1) {
                $reasons[] = 'a quoted SQL '.strtoupper($f[1]).'( over a quantity or price';

                break;
            }
        }
    }

    return array_values(array_unique($reasons));
}

/** A PHP file with every comment turned into spaces, line for line. Quoted strings are kept. */
function withoutPhpComments(string $text): string
{
    $out = '';

    foreach (token_get_all($text) as $token) {
        if (! is_array($token)) {
            $out .= $token;

            continue;
        }

        $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? blank($token[1]) : $token[1];
    }

    return $out;
}

/** A Blade file with every {{-- comment --}} turned into spaces, line for line. */
function withoutBladeComments(string $text): string
{
    return (string) preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $match): string => blank($match[0]), $text);
}

/** The same text with everything but its line breaks made a space. */
function blank(string $text): string
{
    return (string) preg_replace('/[^\n]/', ' ', $text);
}
