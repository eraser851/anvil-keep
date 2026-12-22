<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One save at a time, on MySQL and MariaDB.
 *
 * Most of Keep's saves read first (the transaction as it is, every investment
 * activity) and then write what they worked out. When two people, or two
 * tabs, save at the same moment, the second can read before the first has
 * finished and write after it:
 *
 *  - MySQL lets it. What it read is out of date by then, and it is written
 *    back over the first save: lots worked out without the other's purchase,
 *    a skipped row imported twice.
 *  - MariaDB 11.6.2 and later refuses it ("Record has changed since last
 *    read", error 1020): the second person gets an error page and their save
 *    is undone.
 *
 * So a save starts by locking one row, the first person's in "users", before
 * it reads anything. A second save waits there until the first is finished,
 * and then reads what the first wrote. The row itself is not changed. It is
 * there from the end of setup; before that there is nobody to wait for, and
 * locking no row does no harm.
 *
 * SQLite needs none of this: its transactions take the one write lock when
 * they begin (config/database.php, transaction_mode).
 *
 * What was read before the save began (a model the page's address named, for
 * one) is still as old as it was: read it again inside, with refresh(), and
 * make there the checks the save depends on.
 *
 * A save the database stops all the same, its wait run out for one, is undone
 * and the person told so ({@see TurnMissed}).
 *
 * A save that only adds rows, or whose first statement is its write, may use
 * DB::transaction(). One that calls another of Keep's saves may not: it has to
 * take its turn itself, first, since inside it the other no longer can.
 */
final class Saving
{
    /**
     * Run a save in a database transaction, after any other save under way.
     * Inside a transaction already open it takes no turn of its own; like
     * DB::transaction() there, it can still be undone alone.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    public static function run(Closure $save): mixed
    {
        return DB::transaction(static function () use ($save): mixed {
            self::takeTurn();

            return $save();
        });
    }

    /** The same start, for a caller that ends the transaction itself (a preview, which rolls it back). */
    public static function begin(): void
    {
        DB::beginTransaction();

        try {
            self::takeTurn();
        } catch (Throwable $e) {
            // The wait ran out, say: nothing is left open.
            DB::rollBack();

            throw $e;
        }
    }

    private static function takeTurn(): void
    {
        if (DB::transactionLevel() !== 1 || ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::table('users')->orderBy('id')->limit(1)->lockForUpdate()->get(['id']);
    }
}
