<?php

namespace App\Invest\PriceFiles;

use App\Invest\Lots;
use App\Invest\SymbolsOnDays;
use App\Money\Quantity;
use App\Settings\HouseholdSettings;
use Brick\Math\BigDecimal;
use JsonException;

/**
 * The last positions file of each investment account, kept so the holdings
 * page can warn about a quantity that differs (Keep 0.5, plan section I,
 * mockup holdings-difference.html; step 9's open question (z)).
 *
 * What is kept is the FILE's side only: its name, its day, and each security's
 * quantity in it with its lines. The difference is never stored: it is worked
 * out again, each time it is shown, against what Keep's lots hold in that
 * account at the end of that day (Lots::heldOn()), so an activity added or
 * corrected since makes the warning go. A later positions file for the
 * account replaces the one kept. Kept with the household's settings
 * (keep_settings, "positions_check:12" for account 12), so it travels in
 * exports and backups; no table is added.
 */
final class PositionsChecks
{
    /**
     * The most bytes a setting's value holds on MySQL and MariaDB (a TEXT
     * column; SQLite has no limit). A file's check that would be longer is
     * kept without its line numbers, and one longer even then isn't kept
     * (Keep 0.5, step 13): a marker says it was too large, and the import's
     * message and Holdings say so (decision (yyy)).
     */
    public const MAX_BYTES = 65535;

    public function __construct(private readonly HouseholdSettings $settings) {}

    /**
     * Keep a positions file's quantities, after its prices were set. False
     * when the file is too large to keep them (decision (yyy)): then only a
     * small marker is kept, its name and day and that it was too large, so
     * Holdings can say so; an older file's quantities are not kept either.
     */
    public function remember(int $accountId, string $fileName, PositionsFile $file): bool
    {
        $rows = array_map(static fn (array $p): array => [
            'security_id' => (int) $p['security_id'],
            'quantity' => (string) $p['file_quantity'],
            'lines' => array_values(array_map('intval', $p['lines'])),
        ], $file->positions);

        $encoded = self::encode($fileName, $file->date, $rows);
        $this->settings->set(self::name($accountId), $encoded ?? self::tooLarge($fileName, $file->date));

        return $encoded !== null;
    }

    /**
     * What is kept for a file too large to keep its quantities: its name, its
     * day and "too_large", a few hundred bytes at most.
     */
    public static function tooLarge(string $fileName, string $date): string
    {
        return json_encode([
            'file_name' => mb_substr($fileName, 0, 255),
            'date' => $date,
            'too_large' => true,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * What is kept for a file: its name, day and rows as JSON, within
     * MAX_BYTES. Without the line numbers when they make it too long; null
     * when it is too long even then.
     *
     * @param  list<array{security_id: int, quantity: string, lines: list<int>}>  $rows
     */
    public static function encode(string $fileName, string $date, array $rows): ?string
    {
        $json = static fn (array $rows): string => json_encode([
            'file_name' => mb_substr($fileName, 0, 255),
            'date' => $date,
            'rows' => $rows,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $whole = $json($rows);

        if (strlen($whole) <= self::MAX_BYTES) {
            return $whole;
        }

        $short = $json(array_map(static fn (array $row): array => ['lines' => []] + $row, $rows));

        return strlen($short) <= self::MAX_BYTES ? $short : null;
    }

    /**
     * The account's last positions file and what differs from Keep's lots on
     * its day, worked out now: each security whose quantity differs (with
     * Keep's quantity, the file's and its lines), and each holding Keep has
     * that the file had no row for. Null when the account has no file kept.
     * A file too large to keep its quantities has no differences and
     * too_large true.
     *
     * @return array{file_name: string, date: string, too_large: bool, differences: list<array{security_id: int, symbol: string, keep: Quantity|null, file: string|null, lines: list<int>}>}|null
     */
    public function check(int $accountId): ?array
    {
        $kept = $this->kept($accountId);

        if ($kept === null) {
            return null;
        }

        if ($kept['too_large']) {
            return ['file_name' => $kept['file_name'], 'date' => $kept['date'], 'too_large' => true, 'differences' => []];
        }

        $held = app(Lots::class)->heldOn($accountId, $kept['date']);
        $symbols = new SymbolsOnDays;
        $differences = [];
        $inFile = [];

        foreach ($kept['rows'] as $row) {
            $securityId = (int) $row['security_id'];
            $inFile[$securityId] = true;
            $keep = $held[$securityId] ?? null;
            $same = BigDecimal::of((string) $row['quantity'])->compareTo($keep?->decimal() ?? BigDecimal::zero()) === 0;

            if (! $same) {
                $differences[] = ['security_id' => $securityId, 'symbol' => $symbols->symbolOn($securityId, $kept['date']), 'keep' => $keep, 'file' => (string) $row['quantity'], 'lines' => array_map('intval', (array) $row['lines'])];
            }
        }

        foreach ($held as $securityId => $quantity) {
            if (! isset($inFile[$securityId])) {
                $differences[] = ['security_id' => $securityId, 'symbol' => $symbols->symbolOn($securityId, $kept['date']), 'keep' => $quantity, 'file' => null, 'lines' => []];
            }
        }

        return ['file_name' => $kept['file_name'], 'date' => $kept['date'], 'too_large' => false, 'differences' => $differences];
    }

    /** @return array{file_name: string, date: string, too_large: bool, rows: list<array<string, mixed>>}|null */
    private function kept(int $accountId): ?array
    {
        $json = $this->settings->get(self::name($accountId));

        if ($json === null || $json === '') {
            return null;
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || ! isset($data['file_name'], $data['date'])) {
            return null;
        }

        if (($data['too_large'] ?? false) === true) {
            return ['file_name' => (string) $data['file_name'], 'date' => (string) $data['date'], 'too_large' => true, 'rows' => []];
        }

        if (! isset($data['rows']) || ! is_array($data['rows'])) {
            return null;
        }

        return ['file_name' => (string) $data['file_name'], 'date' => (string) $data['date'], 'too_large' => false, 'rows' => array_values(array_filter($data['rows'], 'is_array'))];
    }

    /** "positions_check:12" for account 12. */
    public static function name(int $accountId): string
    {
        return 'positions_check:'.$accountId;
    }
}
