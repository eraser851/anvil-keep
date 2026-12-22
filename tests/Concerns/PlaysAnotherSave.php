<?php

namespace Tests\Concerns;

use App\Categories\CategoryService;
use App\Support\KeepException;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Another save finishing while this one waits for its turn
 * (App\Support\Saving), played in one process. With RunsOnEngines.
 */
trait PlaysAnotherSave
{
    /**
     * What another save does while the next one waits for its turn: its change
     * is made at the moment the next save begins, after everything that save
     * read before it and before anything it reads inside.
     */
    private function whileItWaits(Closure $other): void
    {
        // The first page anyone opens adds these, in a transaction of its own; not this one.
        app(CategoryService::class)->installStarterSet();

        $done = false;
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($other, &$done): void {
            if (! $done && $event->connection->transactionLevel() === 1) {
                $done = true;
                $other();
            }
        });
    }

    /** @param  Closure(): mixed  $save */
    private function assertRefused(string $words, Closure $save): void
    {
        try {
            $save();
        } catch (KeepException $e) {
            $this->assertStringContainsString($words, $e->getMessage());
            $this->assertSame(0, DB::transactionLevel());

            return;
        }

        $this->fail('It went through.');
    }

    /**
     * The first thing the save asks the database is for its turn. SQLite
     * needs none, so there the connection is called a MySQL one for this
     * test: Saving then sends the same statement (without the "for update"
     * that SQLite has no words for), which is enough to see that it is first.
     *
     * @param  Closure(): mixed  $save
     * @param  bool  $sinceItBegan  leave out what came before its (last) transaction
     */
    private function assertTakesItsTurnFirst(Closure $save, bool $sinceItBegan = false): void
    {
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = str_replace('`', '"', strtolower($query->sql));
        });

        if ($sinceItBegan) {
            Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$statements): void {
                $statements = $event->connection->transactionLevel() === 1 ? [] : $statements;
            });
        }

        if ($this->engine() === 'sqlite') {
            (function (): void {
                $this->config['driver'] = 'mysql';
            })->call(DB::connection());
        }

        $save();

        $this->assertStringStartsWith('select "id" from "users" order by "id" asc limit 1', $statements[0]);
        $this->assertGreaterThan(2, count($statements), 'and then it does what it is for');
    }
}
