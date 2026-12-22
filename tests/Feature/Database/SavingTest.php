<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Support\Saving;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * App\Support\Saving: how a save begins. On MySQL and MariaDB its first
 * statement locks the first person's row; on SQLite it adds no statement at
 * all; inside a save already under way it adds none on any engine.
 */
class SavingTest extends TestCase
{
    use RunsOnEngines;

    /** @var list<string> */
    private array $statements = [];

    private function listen(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            $this->statements[] = strtolower($query->sql);
        });
    }

    /** What a save's start adds before its own statements: the locking read, or nothing on SQLite. */
    private function assertItTookItsTurnOnce(): void
    {
        $locks = array_values(array_filter($this->statements, static fn (string $sql): bool => str_contains($sql, 'for update')));

        if ($this->engine() === 'sqlite') {
            $this->assertCount(1, $this->statements, implode("\n", $this->statements));

            return;
        }

        $this->assertCount(1, $locks, implode("\n", $this->statements));
        $this->assertSame($locks[0], $this->statements[0], 'the lock comes before anything is read');
        $this->assertStringContainsString('users', $locks[0]);
        $this->assertCount(2, $this->statements, implode("\n", $this->statements));
    }

    public function test_a_save_takes_its_turn_first_and_gives_back_what_it_made(): void
    {
        User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => Hash::make('a long test password')]);
        $this->listen();

        $made = Saving::run(function (): int {
            $this->assertSame(1, DB::transactionLevel());

            return DB::table('accounts')->count() + 7;
        });

        $this->assertSame(7, $made);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertItTookItsTurnOnce();
    }

    public function test_a_save_inside_another_takes_no_second_turn(): void
    {
        $this->listen();

        Saving::run(fn (): int => Saving::run(function (): int {
            $this->assertSame(2, DB::transactionLevel());

            return DB::table('accounts')->count();
        }));

        $this->assertItTookItsTurnOnce();
    }

    public function test_with_nobody_set_up_yet_a_save_still_goes_through(): void
    {
        $this->assertSame(0, DB::table('users')->count());

        $this->assertSame(0, Saving::run(fn (): int => DB::table('accounts')->count()));

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_save_that_fails_is_undone_and_leaves_nothing_open(): void
    {
        try {
            Saving::run(function (): void {
                DB::table('category_groups')->insert(['name' => 'Half made', 'position' => 99, 'kind' => 'out']);

                throw new RuntimeException('stopped');
            });
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('stopped', $e->getMessage());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('category_groups')->count());
    }

    public function test_a_preview_begins_the_same_way_and_ends_it_itself(): void
    {
        $this->listen();
        Saving::begin();
        DB::table('accounts')->count();

        $this->assertSame(1, DB::transactionLevel());
        $this->assertItTookItsTurnOnce();
        DB::rollBack();
    }
}
