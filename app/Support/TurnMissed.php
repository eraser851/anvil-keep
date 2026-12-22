<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Throwable;

/**
 * A save that could not take its turn ({@see Saving}): the database stopped it
 * because of another save at the same moment.
 *
 * MySQL and MariaDB say so with three error numbers, and only these:
 *  - 1205: the wait for the other save ran out;
 *  - 1213: each save waited for the other, and this one was chosen to stop;
 *  - 1020: MariaDB refused to write over a row changed since it was read.
 *
 * bootstrap/app.php answers these with the page errors/another-save, which says
 * that nothing was saved and to do it again. Every other database error keeps
 * the plain 500 page.
 */
final class TurnMissed
{
    private const NUMBERS = [1205, 1213, 1020];

    private const SAVED = 'keep.saved';

    /**
     * Whether the page may be shown: one of the three, in a request that had
     * saved nothing before it (or "nothing was saved" would not be true).
     */
    public static function is(Throwable $e, Request $request): bool
    {
        if ($request->attributes->get(self::SAVED) === true) {
            return false;
        }

        // Stopped inside a save within a save, Laravel wraps the error in one without a number.
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof QueryException) {
                return in_array(config('database.connections.'.$at->getConnectionName().'.driver'), ['mysql', 'mariadb'], true)
                    && in_array((int) ($at->errorInfo[1] ?? 0), self::NUMBERS, true);
            }
        }

        return false;
    }

    /** A save of this request is finished and kept (AppServiceProvider listens for it). */
    public static function savedSomething(Request $request): void
    {
        $request->attributes->set(self::SAVED, true);
    }
}
