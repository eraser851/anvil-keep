<?php

namespace Tests\Feature\Platform;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The page a person sees when MySQL or MariaDB stopped their save because of
 * another one at the same moment (Keep 0.6, App\Support\TurnMissed): for
 * exactly three error numbers, on those two engines, and only where nothing
 * was saved. The errors here are made by the test, as the drivers make them,
 * so this runs on every engine; that the servers do raise them is
 * TwoWritersTest's to show.
 */
class AnotherSaveTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private const WORDS = 'Another save was under way at the same moment, so this one was stopped. Nothing was saved. Go back and do it again.';

    private static function stopped(int $number, string $connection = 'mysql', string $says = 'stopped'): QueryException
    {
        $driver = new PDOException("SQLSTATE[HY000]: General error: {$number} {$says}");
        $driver->errorInfo = ['HY000', $number, $says];

        return new QueryException($connection, 'update "transactions" set "payee" = ?', ['Corner cafe'], $driver);
    }

    /** From now on, the first statement that contains these words is stopped with this error. */
    private function stopAt(string $words, QueryException $with): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($words, $with, &$done): void {
            if (! $done && str_contains(str_replace('`', '"', strtolower($sql)), $words)) {
                $done = true;

                throw $with;
            }
        });
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function turnsMissed(): array
    {
        return [
            'the wait ran out, MySQL' => [1205, 'mysql'],
            'each waited for the other, MySQL' => [1213, 'mysql'],
            'the wait ran out, MariaDB' => [1205, 'mariadb'],
            'each waited for the other, MariaDB' => [1213, 'mariadb'],
            'the row changed since it was read, MariaDB' => [1020, 'mariadb'],
        ];
    }

    #[DataProvider('turnsMissed')]
    public function test_a_save_stopped_by_another_says_so_and_is_still_logged(int $number, string $connection): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->level, $event->message];
        });
        $error = self::stopped($number, $connection);
        Route::middleware('web')->post('/_test/save', static fn () => throw $error);

        $this->post('/_test/save')->assertStatus(409)
            ->assertHeaderMissing('Retry-After')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertSee('Error 409')->assertSee('Not saved')->assertSee(self::WORDS)->assertSee('Go to the home page')
            ->assertDontSee('Corner cafe')->assertDontSee('SQLSTATE');
        $this->postJson('/_test/save')->assertStatus(409)->assertHeaderMissing('Retry-After')->assertExactJson(['message' => self::WORDS]);

        $this->assertSame([['error', $error->getMessage()], ['error', $error->getMessage()]], $logged, 'the log line is the one it always was');
    }

    public function test_one_stopped_inside_a_save_within_a_save_is_known_by_what_it_wraps(): void
    {
        Route::middleware('web')->post('/_test/save', static fn () => throw new DeadlockException('Deadlock found', 0, self::stopped(1213)));

        $this->post('/_test/save')->assertStatus(409)->assertSee(self::WORDS);
    }

    /** @return array<string, array{0: PDOException}> */
    public static function otherErrors(): array
    {
        return [
            'a row that is there already' => [self::stopped(1062)],
            'a statement the server cannot read' => [self::stopped(1064, 'mariadb')],
            'the same number from another driver' => [self::stopped(1205, 'sqlite')],
            'no number' => [new PDOException('SQLSTATE[HY000] [2002] Connection refused')],
            'the words without the number' => [self::stopped(2006, 'mysql', 'Lock wait timeout exceeded; try restarting transaction')],
        ];
    }

    #[DataProvider('otherErrors')]
    public function test_every_other_database_error_keeps_the_plain_page(PDOException $error): void
    {
        Route::middleware('web')->post('/_test/save', static fn () => throw $error);

        $this->post('/_test/save')->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('Nothing was saved');
        $this->postJson('/_test/save')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    }

    public function test_a_real_save_stopped_part_way_keeps_nothing_and_leaves_nothing_open(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $history = DB::table('activity_history')->count();
        // The name is written, and the history that belongs to it is stopped.
        $this->stopAt('insert into "activity_history"', self::stopped(1213));

        $this->put(route('categories.update', $groceries), ['name' => 'Food shop', 'group' => $groceries->group_id])
            ->assertStatus(409)->assertSee(self::WORDS);

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('Groceries', Category::query()->findOrFail($groceries->id)->name);
        $this->assertSame($history, DB::table('activity_history')->count());

        // Done again, it goes through.
        $this->put(route('categories.update', $groceries), ['name' => 'Food shop', 'group' => $groceries->group_id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Food shop', $groceries->refresh()->name);
    }

    public function test_nothing_was_saved_is_not_said_where_something_was(): void
    {
        $checking = $this->account();
        // The transaction is saved; the bills looked at after it are stopped.
        $this->stopAt('from "recurring_items"', self::stopped(1205));

        $this->post(route('transactions.store'), ['account' => $checking->id, 'date' => '2026-02-03', 'direction' => 'out', 'amount' => '8.40', 'payee' => 'Corner cafe'])
            ->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('Nothing was saved');

        $this->assertSame(1, Transaction::query()->count());
    }
}
