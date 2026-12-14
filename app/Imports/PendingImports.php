<?php

namespace App\Imports;

use Anvil\Core\Clock;
use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use App\Imports\Csv\CsvColumns;
use JsonException;

/**
 * A statement file on its way in, between choosing it and importing it: the
 * steps of the import flow (matching the accounts or the columns, then the
 * review) each read it again, and only the last one changes anything.
 *
 * The file waits in the data folder ("pending-imports", outside the web root,
 * private to this install) under a random name, with the choices made so far
 * beside it. It is removed when it is imported or the import is cancelled,
 * and any left over from a day ago are removed when the next file comes in.
 * Only the person who chose it can go on with it.
 */
final class PendingImports
{
    /** The folder in the data folder. */
    public const FOLDER = 'pending-imports';

    /** How long a file may wait. */
    private const HOURS = 24;

    /**
     * @param  string  $folder  the folder in the data folder: a statement's by default; a price or
     *                          positions file waits in its own (Keep 0.5, App\Http\Controllers\PriceImportController)
     */
    public function __construct(private readonly string $folder = self::FOLDER) {}

    /**
     * Keep a file that was just chosen, and give its name for the next steps.
     */
    public function put(string $fileName, string $bytes, ?int $accountId, ?int $userId): string
    {
        $this->prune();

        $folder = DataDirectory::path($this->folder);

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new ImportFileException('The file could not be kept for the next step: Keep cannot write to its data folder.');
        }

        $token = bin2hex(random_bytes(16));
        AtomicFile::write($this->bytesPath($token), $bytes);
        $this->write($token, [
            'file_name' => mb_substr($fileName === '' ? 'statement' : $fileName, 0, 255),
            'user_id' => $userId,
            'created_at' => Clock::utc()->toIso8601String(),
            'choices' => ['account_id' => $accountId],
        ]);

        return $token;
    }

    /** A waiting file, or null when there is none of that name for this person. */
    public function find(string $token, ?int $userId): ?PendingImport
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $token) !== 1 || ! is_file($this->metaPath($token)) || ! is_file($this->bytesPath($token))) {
            return null;
        }

        try {
            $meta = json_decode((string) file_get_contents($this->metaPath($token)), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($meta) || ($meta['user_id'] ?? null) !== $userId) {
            return null;
        }

        return new PendingImport($token, (string) $meta['file_name'], (array) ($meta['choices'] ?? []), fn (): string => (string) file_get_contents($this->bytesPath($token)));
    }

    /**
     * Change the choices made for a waiting file.
     *
     * @param  array<string, mixed>  $choices  merged into the ones already made
     */
    public function choose(PendingImport $pending, array $choices): PendingImport
    {
        $meta = json_decode((string) file_get_contents($this->metaPath($pending->token)), true, 16, JSON_THROW_ON_ERROR);
        $meta['choices'] = array_replace((array) ($meta['choices'] ?? []), $choices);
        $this->write($pending->token, $meta);

        return new PendingImport($pending->token, $pending->fileName, $meta['choices'], fn (): string => $pending->bytes());
    }

    /** Remove a waiting file. */
    public function forget(PendingImport $pending): void
    {
        @unlink($this->bytesPath($pending->token));
        @unlink($this->metaPath($pending->token));
    }

    /** Remove files that have waited longer than a day. */
    public function prune(): void
    {
        $folder = DataDirectory::path($this->folder);
        $before = time() - self::HOURS * 3600;

        foreach (glob($folder.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_file($path) && (int) @filemtime($path) < $before) {
                @unlink($path);
            }
        }
    }

    /** @param array<string, mixed> $meta */
    private function write(string $token, array $meta): void
    {
        AtomicFile::write($this->metaPath($token), json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function bytesPath(string $token): string
    {
        return DataDirectory::path($this->folder.DIRECTORY_SEPARATOR.$token.'.file');
    }

    private function metaPath(string $token): string
    {
        return DataDirectory::path($this->folder.DIRECTORY_SEPARATOR.$token.'.json');
    }

    /**
     * The request a waiting file and its choices make, for a preview or the import.
     *
     * @param  list<int>  $keep  the possible duplicates to keep, by row
     * @param  array<int, int>  $links  suggested transfers ticked, by row
     * @param  array<int, int>  $matches  transactions typed by hand ticked as the same, by row
     * @param  array<int, int>  $transfers  rows another app marks as transfers, ticked: by row, the account (Keep 0.3)
     */
    public static function request(PendingImport $pending, array $keep = [], array $links = [], array $matches = [], array $transfers = []): ImportRequest
    {
        $choices = $pending->choices;
        $columns = isset($choices['columns']) && is_array($choices['columns']) ? CsvColumns::fromArray($choices['columns']) : null;
        $accounts = [];

        foreach ((array) ($choices['accounts'] ?? []) as $position => $choice) {
            $accounts[(int) $position] = is_numeric($choice) ? (int) $choice : (string) $choice;
        }

        return new ImportRequest(
            $pending->fileName,
            $pending->bytes(),
            isset($choices['account_id']) ? (int) $choices['account_id'] : null,
            $columns,
            (bool) ($choices['remember_columns'] ?? true),
            $accounts,
            array_map('boolval', array_combine(array_map('intval', array_keys((array) ($choices['remember_ids'] ?? []))), array_values((array) ($choices['remember_ids'] ?? [])))),
            array_combine(array_map('intval', array_keys((array) ($choices['new_accounts'] ?? []))), array_values((array) ($choices['new_accounts'] ?? []))),
            $keep,
            $links,
            $matches,
            $pending->token,
            isset($choices['source']) ? (string) $choices['source'] : null,
            array_map(static fn (mixed $id): ?int => is_numeric($id) ? (int) $id : null, (array) ($choices['category_map'] ?? [])),
            (bool) ($choices['day_first'] ?? false),
            isset($choices['file_account']) ? (string) $choices['file_account'] : null,
            $transfers,
        );
    }
}
