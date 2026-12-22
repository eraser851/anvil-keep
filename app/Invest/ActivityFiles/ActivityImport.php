<?php

namespace App\Invest\ActivityFiles;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invest\ActivityBatchRefused;
use App\Invest\ActivityKind;
use App\Invest\ActivityPreview;
use App\Invest\ActivityService;
use App\Models\Import;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Importing an activity file (Keep 0.5, plan step 10): every row the review
 * shows as imported, added through App\Invest\ActivityService::addMany() in
 * one database transaction, so a file the replay refuses (a sale of more than
 * is held, say) keeps nothing and says which line and why. check() does the
 * same inside a transaction it then rolls back, so the review can say so
 * before the button.
 */
final class ActivityImport
{
    public function __construct(private readonly ActivityService $service) {}

    /**
     * Add the file's rows to import, and record the file as an import (kind
     * "activity", the follow-up to step 10) that every activity it adds points
     * at, a transfer's two halves both, so it can be undone as a whole
     * (ActivityImports). Nothing is recorded when the file adds nothing.
     *
     * $file is described by $source: its name, its bytes, the account, the
     * waiting file's token (unique, so a second press of the button imports
     * nothing twice) and the mapping used.
     *
     * The file is read again once it is this save's turn: another file, or a
     * person typing, may have added some of its rows since the review, and
     * those are left out as they would have been there.
     *
     * @param  array{file_name: string, bytes: string, account_id: int, token: string|null, mapping: array<string, mixed>}  $source
     * @return array{import: Import|null, made: array<int, list<int>>, file: ActivityFile} the import, the activity ids made, by line, and the file as it was read then
     *
     * @throws KeepException naming the line refused; nothing is kept
     */
    public function commit(ActivityFile $file, array $source): array
    {
        try {
            return Saving::run(function () use (&$file, $source): array {
                if ($source['token'] !== null && Import::query()->where('pending_token', $source['token'])->exists()) {
                    throw new KeepException('This file was already imported. Nothing was imported twice.');
                }

                $file = $file->readAgain();
                $entries = $file->entries();

                if ($entries === []) {
                    return ['import' => null, 'made' => [], 'file' => $file];
                }

                $counts = $file->counts();

                try {
                    $import = Import::query()->create([
                        'kind' => Import::ACTIVITY,
                        'file_name' => mb_substr($source['file_name'], 0, 255),
                        'file_hash' => hash('sha256', $source['bytes']),
                        'file_size' => strlen($source['bytes']),
                        'format' => 'csv',
                        'account_id' => $source['account_id'],
                        'csv_mapping' => json_encode($source['mapping'], JSON_THROW_ON_ERROR),
                        'pending_token' => $source['token'],
                        'row_count' => count($file->rows),
                        'duplicate_count' => $counts[ActivityFile::DUPLICATE],
                        'already_count' => $counts[ActivityFile::ALREADY],
                        'unreadable_count' => $counts[ActivityFile::UNREADABLE],
                        'skipped_count' => $counts[ActivityFile::UNKNOWN_ACTION] + $counts[ActivityFile::SKIPPED] + $counts[ActivityFile::UNKNOWN_SYMBOL] + $counts[ActivityFile::REFUSED],
                        'user_id' => auth()->id(),
                        'imported_at' => Clock::utc(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw new KeepException('This file was already imported. Nothing was imported twice.');
                }

                $made = $this->service->addMany($entries, $import->id);
                $import->added_count = count($made);
                $import->save();

                History::record(Action::ACTIVITY_FILE_IMPORTED, 'import', $import->id, null, [
                    'file_name' => $import->file_name,
                    'account_id' => $import->account_id,
                    'activities' => count(array_merge(...array_values($made))),
                    'rows' => count($made),
                ], ['import_id' => $import->id, 'account_id' => $import->account_id]);

                return ['import' => $import->refresh(), 'made' => $made, 'file' => $file];
            });
        } catch (ActivityBatchRefused $e) {
            throw new KeepException(self::refusal($file, $e));
        }
    }

    /**
     * Whether the file's rows would be added, without keeping anything: null
     * when they would, else the refusal (with its line).
     *
     * @return array{line: int|null, message: string}|null
     */
    public function check(ActivityFile $file): ?array
    {
        $entries = $file->entries();

        if ($entries === []) {
            return null;
        }

        ActivityPreview::beginWriting();

        try {
            $this->service->addMany($entries);

            return null;
        } catch (ActivityBatchRefused $e) {
            return ['line' => is_int($e->key) ? $e->key : null, 'message' => self::refusal($file, $e)];
        } catch (KeepException $e) {
            return ['line' => null, 'message' => $e->getMessage()];
        } finally {
            DB::rollBack();
        }
    }

    /** "Line 17 (Sell HLI on Aug 14, 2026) can't be imported: ... Nothing was imported." */
    private static function refusal(ActivityFile $file, ActivityBatchRefused $e): string
    {
        $row = is_int($e->key) ? $file->row($e->key) : null;

        if ($row === null) {
            return sprintf('With this file\'s rows, an activity already in Keep would be refused. %s Nothing was imported: check the file\'s rows against that activity.', $e->getMessage());
        }

        return sprintf(
            'Line %d (%s%s on %s) can\'t be imported. %s Nothing was imported: correct the file or Keep\'s activity, and import it again.',
            $row['line'],
            ActivityKind::from((string) $row['kind'])->label(),
            $row['symbol'] === '' ? '' : ' '.$row['symbol'],
            Show::shortDay((string) $row['date']),
            $e->getMessage(),
        );
    }
}
