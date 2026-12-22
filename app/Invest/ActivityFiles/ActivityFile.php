<?php

namespace App\Invest\ActivityFiles;

use App\Imports\Csv\CsvFile;
use App\Invest\ActivityKind;
use App\Models\Account;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * An investment account's activity file read with its mapping (Keep 0.5, plan
 * section G and step 10): each row's action made a kind, its symbols matched
 * to the securities that had them on its day, its numbers read exactly, and
 * the activity it would add, as App\Invest\ActivityService::addMany() takes
 * it. Nothing is written here; App\Invest\ActivityFiles\ActivityImport adds
 * what the review shows.
 *
 * Each row ends in one state:
 * - import: added by the import (with notes: a sign flipped, read by its
 *   action; a sale's lots; where a transfer goes);
 * - duplicate: the same as an earlier row of the file (by the file's own id
 *   when it has an id column, else the same date, kind, symbol, quantity and
 *   amount): left out, unless "Import it anyway" is ticked;
 * - already: the same as an activity already in the account (by the file's
 *   id kept on it, else the same date, kind, security, quantity and amount):
 *   left out, unless ticked, so the same file imported twice adds nothing;
 * - unknown_action: an action this account has no kind for: listed, not
 *   imported, with "Map it";
 * - skipped: an action set to "Not imported" for this account;
 * - unreadable: no date, a date that isn't one, a number that isn't one, a
 *   quantity with more places than its security has, a missing amount...:
 *   listed with the reason;
 * - unknown_symbol: no security has the symbol on the row's day: listed with
 *   "add it" (Keep never adds a security from a file: symbols are yours, plan
 *   section B, as the price file does);
 * - refused: coin for coin with no dollar value, a transfer's network fee
 *   with no dollar value, received coins with no value: refused with the
 *   reason until a value is typed beside it (plan section E).
 *
 * Quantities are read without their sign: the action says which way they go
 * (plan section G, "signs read either way"); a row signed against the file's
 * way is flagged. Money is read exactly and rounded once, half up, to the
 * cent; it is always a plus amount, as the service takes it.
 */
final class ActivityFile
{
    public const IMPORT = 'import';

    public const DUPLICATE = 'duplicate';

    public const ALREADY = 'already';

    public const UNKNOWN_ACTION = 'unknown_action';

    public const SKIPPED = 'skipped';

    public const UNREADABLE = 'unreadable';

    public const UNKNOWN_SYMBOL = 'unknown_symbol';

    public const REFUSED = 'refused';

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, string>  $errors  a typed value that can't be read, by line
     * @param  Closure(): self  $again
     */
    private function __construct(public readonly array $rows, public readonly array $errors, private readonly Closure $again) {}

    /** The same file, read against what is in Keep now: rows added since are left out. */
    public function readAgain(): self
    {
        return ($this->again)();
    }

    /**
     * @param  list<int>  $keep  lines whose duplicate (or row already in Keep) is imported anyway
     * @param  array<int, string>  $typed  values typed for refused rows, by line
     */
    public static function read(CsvFile $file, ActivityMapping $mapping, Account $account, array $keep = [], array $typed = []): self
    {
        $reader = new ActivityRowReader($mapping, $account);
        $rows = [];
        $errors = [];

        foreach ($file->dataRows() as $line => $cells) {
            $row = $reader->read((int) $line, $cells, trim((string) ($typed[(int) $line] ?? '')));

            if (isset($row['typed_error'])) {
                $errors[(int) $line] = $row['typed_error'];
            }

            $rows[] = $row;
        }

        // Rows already in Keep (as many as Keep has), then duplicates in the file; either can be
        // imported anyway. Keep is asked first, so a file imported again with a row imported anyway
        // finds both of its rows there.
        $pools = self::keepPools($account->id);
        $seen = [];

        foreach ($rows as $i => $row) {
            if (! in_array($row['state'], [self::IMPORT, self::REFUSED], true) || ($row['id'] === '' && $row['key'] === '')) {
                continue;
            }

            $kept = in_array($row['line'], $keep, true);
            $fileKey = $row['id'] !== '' ? 'id:'.$row['id'] : 'key:'.$row['key'];
            $first = $seen[$fileKey] ?? null;
            $seen[$fileKey] ??= $row['line'];
            $match = self::takeFrom($pools, $row);

            if ($match !== null) {
                if (! $kept) {
                    $rows[$i]['state'] = self::ALREADY;
                    $rows[$i]['reason'] = $match === 'id' ? sprintf('Already in Keep (ID %s): left out', $row['id']) : 'Already in Keep: left out';
                    $rows[$i]['can_keep'] = true;

                    continue;
                }

                $rows[$i]['notes'][] = 'Keep has one like it already; imported anyway';
                $rows[$i]['kept'] = true;

                continue;
            }

            if ($first === null) {
                continue;
            }

            if (! $kept) {
                $rows[$i]['state'] = self::DUPLICATE;
                $rows[$i]['dup_of'] = $first;
                $rows[$i]['reason'] = $row['id'] !== ''
                    ? sprintf('Duplicate of line %d (ID %s): left out', $first, $row['id'])
                    : sprintf('Duplicate of line %d: left out', $first);
                $rows[$i]['can_keep'] = true;

                continue;
            }

            $rows[$i]['notes'][] = sprintf('The same as line %d, imported anyway', $first);
            $rows[$i]['kept'] = true;
        }

        return new self($rows, $errors, static fn (): self => self::read($file, $mapping, $account->refresh(), $keep, $typed));
    }

    /** @return array<string, int> how many rows end in each state, and how many have their sign flipped */
    public function counts(): array
    {
        $counts = array_fill_keys([self::IMPORT, self::DUPLICATE, self::ALREADY, self::UNKNOWN_ACTION, self::SKIPPED, self::UNREADABLE, self::UNKNOWN_SYMBOL, self::REFUSED], 0) + ['flipped' => 0];

        foreach ($this->rows as $row) {
            $counts[$row['state']]++;

            if ($row['state'] === self::IMPORT && $row['flipped']) {
                $counts['flipped']++;
            }
        }

        return $counts;
    }

    /**
     * What importing the file adds, for ActivityService::addMany(): one entry
     * per row to import, by its line, in the order of their days (each day in
     * plan section C's order, then the file's order), so a file listed newest
     * first is added as one listed oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function entries(): array
    {
        $rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['state'] === self::IMPORT));
        usort($rows, static fn (array $a, array $b): int => [$a['date'], ActivityKind::from($a['kind'])->dayOrder(), $a['line']] <=> [$b['date'], ActivityKind::from($b['kind'])->dayOrder(), $b['line']]);
        $entries = [];

        foreach ($rows as $row) {
            $entries[$row['line']] = $row['entry'];
        }

        return $entries;
    }

    /** One row by its line, or null. */
    public function row(int $line): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['line'] === $line) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Each action in the file, with how many rows have it, in the order first seen.
     *
     * @return array<string, int>
     */
    public static function actionsIn(CsvFile $file, ?string $column): array
    {
        if ($column === null) {
            return [];
        }

        $index = array_search($column, $file->columnNames(), true);
        $actions = [];

        foreach ($file->dataRows() as $cells) {
            $action = trim((string) ($cells[$index] ?? ''));

            if ($action !== '') {
                $actions[$action] = ($actions[$action] ?? 0) + 1;
            }
        }

        return $actions;
    }

    /** The first and last day of the rows that could be read, or null. */
    public function dateRange(): ?array
    {
        $dates = array_values(array_filter(array_column($this->rows, 'date')));

        return $dates === [] ? null : [min($dates), max($dates)];
    }

    /**
     * The account's activities as the duplicate check counts them: by the
     * file's id kept on them, and by date, kind, security, quantity and amount.
     *
     * @return array{ids: array<string, int>, keys: array<string, int>, keys_without_id: array<string, int>}
     */
    private static function keepPools(int $accountId): array
    {
        $pools = ['ids' => [], 'keys' => [], 'keys_without_id' => []];

        foreach (DB::table('investment_activities')->where('account_id', $accountId)->get(['kind', 'date', 'security_id', 'quantity', 'amount_minor', 'external_id']) as $a) {
            $key = self::keyOf(substr((string) $a->date, 0, 10), (string) $a->kind, $a->security_id === null ? null : (int) $a->security_id, $a->quantity === null ? null : (string) $a->quantity, $a->amount_minor === null ? null : (int) $a->amount_minor);
            $pools['keys'][$key] = ($pools['keys'][$key] ?? 0) + 1;

            if ($a->external_id === null || $a->external_id === '') {
                $pools['keys_without_id'][$key] = ($pools['keys_without_id'][$key] ?? 0) + 1;
            } else {
                $pools['ids'][(string) $a->external_id] = ($pools['ids'][(string) $a->external_id] ?? 0) + 1;
            }
        }

        return $pools;
    }

    /**
     * Whether Keep already has the row's activity, and how it was found ("id"
     * or "key"), or null. Each of Keep's activities answers for one row only.
     */
    private static function takeFrom(array &$pools, array $row): ?string
    {
        $key = $row['key'];

        if ($row['id'] !== '' && ($pools['ids'][$row['id']] ?? 0) > 0) {
            $pools['ids'][$row['id']]--;
            $pools['keys'][$key] = max(0, ($pools['keys'][$key] ?? 0) - 1);

            return 'id';
        }

        if ($key === '') {
            return null;
        }

        // A row with an id is matched by its other fields only to activities that came without one (typed by hand).
        $pool = $row['id'] !== '' ? 'keys_without_id' : 'keys';

        if (($pools[$pool][$key] ?? 0) > 0) {
            $pools['keys'][$key] = max(0, ($pools['keys'][$key] ?? 0) - 1);
            $pools['keys_without_id'][$key] = max(0, ($pools['keys_without_id'][$key] ?? 0) - 1);

            return 'key';
        }

        return null;
    }

    /** "2025-12-15|dividend|4||1920": what makes two activities the same when the file has no id. */
    public static function keyOf(string $date, string $kind, ?int $securityId, ?string $quantity, ?int $amount): string
    {
        return implode('|', [$date, $kind, $securityId ?? '', $quantity ?? '', $amount ?? '']);
    }
}
