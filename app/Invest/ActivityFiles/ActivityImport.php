<?php

namespace App\Invest\ActivityFiles;

use App\Invest\ActivityBatchRefused;
use App\Invest\ActivityKind;
use App\Invest\ActivityService;
use App\Support\KeepException;
use App\Support\Show;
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
     * Add the file's rows to import.
     *
     * @return array<int, list<int>> the activity ids made, by line
     *
     * @throws KeepException naming the line refused; nothing is kept
     */
    public function commit(ActivityFile $file): array
    {
        $entries = $file->entries();

        if ($entries === []) {
            return [];
        }

        try {
            return $this->service->addMany($entries);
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

        DB::beginTransaction();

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
