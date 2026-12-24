<?php

namespace Tests\Feature\People;

use App\History\Action;
use App\History\Describe;
use App\Models\HistoryEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\BuildsTheTaxYear;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * "Done when › The history" of Keep 0.7: every action in the fixture's script
 * names a person or what started it. The script is the fixture's fifteen
 * months with its budgets, rules, taxes, documents, investments and plans, done
 * by one member; then by nobody signed in, as a command does it.
 */
class WholeScriptHistoryTest extends TestCase
{
    use BuildsThePlan;
    use BuildsTheTaxYear;
    use RunsOnEngines;

    /** What an entry nobody signed in made may say started it. */
    private const STARTERS = ['Someone not signed in', 'Keep, after an upgrade', 'Keep, after a restore', 'The command line'];

    public function test_done_by_a_member_every_entry_names_them(): void
    {
        $luis = HouseholdRoles::make()['luis'];
        $this->actingAs($luis);
        $this->theScript();

        $entries = $this->assertEachIsSaid();
        $this->assertSame([], $entries->filter(static fn (HistoryEntry $e): bool => (int) $e->user_id !== (int) $luis->id)->pluck('action')->unique()->values()->all(), 'Entries that are not Luis\'s.');
        $this->assertSame(['Luis Moreno'], array_values(array_unique(array_column(Describe::entries($entries), 'started_by'))));
    }

    public function test_done_by_no_one_signed_in_every_entry_says_what_started_it(): void
    {
        HouseholdRoles::make();
        auth()->forgetGuards();
        $this->theScript();

        $entries = $this->assertEachIsSaid();
        $this->assertSame([], $entries->whereNotNull('user_id')->pluck('action')->unique()->values()->all());
        $this->assertSame([], array_values(array_diff(array_unique(array_column(Describe::entries($entries), 'started_by')), self::STARTERS)));
    }

    private function theScript(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->addThePlan();
    }

    /** @return Collection<int, HistoryEntry> */
    private function assertEachIsSaid()
    {
        $entries = HistoryEntry::query()->orderBy('id')->get();
        $this->assertGreaterThan(500, $entries->count());
        $this->assertGreaterThan(25, $entries->pluck('action')->unique()->count(), 'The script does many kinds of thing.');
        $names = User::query()->pluck('name')->all();

        foreach (Describe::entries($entries) as $i => $said) {
            $this->assertContains($said['started_by'], [...$names, ...self::STARTERS], $entries[$i]->action);
            $this->assertNotSame('', trim(strip_tags((string) $said['text'])), $entries[$i]->action);
        }

        $this->assertTrue($entries->contains('action', Action::TRANSACTION_BY_RULE), 'What a rule did is in it.');

        return $entries;
    }
}
