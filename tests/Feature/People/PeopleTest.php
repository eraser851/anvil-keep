<?php

namespace Tests\Feature\People;

use Anvil\Core\Clock;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\HouseholdPerson;
use App\Models\User;
use App\People\OneTimeCode;
use App\People\People;
use App\People\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PlaysAnotherSave;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * The household's people as rows and services (Keep 0.7, plan section B, H2
 * to H4). Signing in is FirstSignInTest's and what each role may ask for is
 * PermissionsMatrixTest's.
 */
class PeopleTest extends TestCase
{
    use PlaysAnotherSave;
    use RunsOnEngines;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = HouseholdRoles::make();
        $this->actingAs($this->users['dana']);
    }

    public function test_each_persons_role(): void
    {
        $people = $this->people();

        $this->assertSame(Role::Owner, $people->role($this->users['dana']));
        $this->assertSame(Role::Member, $people->role($this->users['luis']));
        $this->assertSame(Role::Viewer, $people->role($this->users['sam']));
        $this->assertNull($people->role($this->users['elena']), 'Turned off.');
        $this->assertNull($people->role(null));

        $stranger = User::query()->create(['name' => 'Nobody Known', 'email' => 'nobody', 'password' => Hash::make('x')]);
        $this->assertNull($people->role($stranger), 'An account that is none of the household\'s people.');
        $this->assertNull($people->person($this->users['dana']), 'The owner has no row.');
    }

    public function test_adding_a_person_gives_a_code_kept_only_as_a_hash(): void
    {
        [$person, $code] = $this->people()->add('  Noor   Haddad ', ' Noor ', Role::Viewer);

        $this->assertSame(['Noor Haddad', 'noor'], [$person->user->name, $person->user->email]);
        $this->assertSame(Role::Viewer, $person->refresh()->role);
        $this->assertTrue($person->must_choose_password);
        $this->assertSame($this->users['dana']->id, $person->added_by);
        $this->assertCount(3, $code->groups());
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{12}$/D', $code->plain());
        $this->assertTrue(Hash::check($code->plain(), $person->user->password));
        $this->assertEqualsWithDelta(48 * 3600, Clock::utc()->diffInSeconds($person->code_expires_at), 5);

        $entry = HistoryEntry::query()->where('action', Action::PERSON_ADDED)->sole();
        $this->assertSame([$this->users['dana']->id, 'person', $person->user_id], [$entry->user_id, $entry->subject_type, $entry->subject_id]);
        $this->assertNowhere($code->plain());
        $this->assertStringNotContainsString($code->plain(), print_r($code, true));
    }

    public function test_a_code_is_read_however_it_is_typed(): void
    {
        $this->assertSame('K7QDM2XR9F10', OneTimeCode::read(' k7qd-m2xr 9fIo '));
        $this->assertSame('1111', OneTimeCode::read('ilLI'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function refusedNames(): array
    {
        return [
            'no name' => ['  ', 'noor', 'Enter a name.'],
            'a long name' => [str_repeat('n', 121), 'noor', '120 characters or fewer'],
            'no sign-in name' => ['Noor', ' ', 'Enter a sign-in name.'],
            'a long sign-in name' => ['Noor', str_repeat('n', 191), '190 characters or fewer'],
            'one in use' => ['Noor', 'LUIS@example.test', 'Luis Moreno already signs in as luis@example.test. Choose another.'],
            'the owner\'s' => ['Noor', 'dana@example.test', 'Dana Moreno already signs in as'],
            'one turned off' => ['Noor', 'elena@example.test', 'Elena Moreno already signs in as'],
        ];
    }

    #[DataProvider('refusedNames')]
    public function test_a_name_that_cant_be_used(string $name, string $signIn, string $why): void
    {
        $this->assertRefused($why, fn () => $this->people()->add($name, $signIn, Role::Member));
        $this->assertSame(4, User::query()->count());
    }

    public function test_nobody_is_made_an_owner(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->people()->add('Noor', 'noor', Role::Owner);
    }

    public function test_changing_a_role(): void
    {
        $luis = HouseholdRoles::person($this->users['luis']);
        $this->people()->changeRole($luis, Role::Viewer);
        $this->people()->changeRole($luis, Role::Viewer);

        $this->assertSame(Role::Viewer, $this->people()->role($this->users['luis']));
        $entry = HistoryEntry::query()->where('action', Action::PERSON_ROLE_CHANGED)->sole();
        $this->assertSame(['role' => 'member'], $entry->old_values);
        $this->assertSame(['name' => 'Luis Moreno', 'role' => 'viewer'], $entry->new_values);
    }

    public function test_turning_off_ends_every_session_and_the_password(): void
    {
        config(['session.driver' => 'database']);
        $this->storedSession('luis-phone', $this->users['luis']);
        $this->storedSession('luis-laptop', $this->users['luis']);
        $this->storedSession('sam-phone', $this->users['sam']);

        $luis = HouseholdRoles::person($this->users['luis']);
        $this->people()->turnOff($luis);
        $this->people()->turnOff($luis);

        $this->assertSame(['sam-phone'], DB::table('sessions')->pluck('id')->all());
        $this->assertNull($this->people()->role($this->users['luis']));
        $this->assertFalse(Hash::check(HouseholdRoles::PASSWORD, $this->users['luis']->refresh()->password));
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::PERSON_TURNED_OFF)->count());
        $this->assertRefused('is turned off', fn () => $this->people()->newCode($luis));
    }

    public function test_turning_on_again_needs_a_new_code_and_the_old_password_stays_gone(): void
    {
        $elena = HouseholdRoles::person($this->users['elena']);
        $code = $this->people()->turnOn($elena);

        $this->assertSame(Role::Viewer, $this->people()->role($this->users['elena']));
        $this->assertTrue($elena->must_choose_password);
        $this->assertTrue(Hash::check($code->plain(), $this->users['elena']->refresh()->password));
        $this->assertFalse(Hash::check(HouseholdRoles::PASSWORD, $this->users['elena']->password));
        $this->assertRefused('can sign in already', fn () => $this->people()->turnOn($elena));
    }

    public function test_removing_keeps_the_person_and_can_be_taken_back(): void
    {
        $sam = HouseholdRoles::person($this->users['sam']);
        $this->people()->remove($sam);

        $this->assertNotNull($sam->removed_at);
        $this->assertNull($this->people()->role($this->users['sam']));
        $this->assertSame('Sam Moreno', User::query()->findOrFail($this->users['sam']->id)->name);
        $this->assertSame(4, User::query()->count());

        $this->people()->turnOn($sam);
        $this->assertNull($sam->removed_at);
        $this->assertSame(Role::Viewer, $this->people()->role($this->users['sam']));
    }

    /** Two owners' tabs at once: the second change starts from what the first one left. */
    public function test_a_change_starts_from_the_row_as_it_is(): void
    {
        $luis = HouseholdRoles::person($this->users['luis']);
        $this->whileItWaits(fn () => DB::table('household_people')->where('user_id', $this->users['luis']->id)->update(['active' => false]));

        $this->people()->changeRole($luis, Role::Viewer);

        $row = HouseholdPerson::query()->where('user_id', $this->users['luis']->id)->sole();
        $this->assertFalse($row->active, 'Being turned off meanwhile is not undone.');
        $this->assertSame(Role::Viewer, $row->role);
    }

    public function test_adding_takes_its_turn_first(): void
    {
        $this->assertTakesItsTurnFirst(fn () => $this->people()->add('Noor', 'noor', Role::Member));
    }

    private function people(): People
    {
        return app(People::class);
    }

    private function storedSession(string $id, User $user): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }

    /** The code is in no column of the tables that hold people and their history. */
    private function assertNowhere(string $secret): void
    {
        foreach (['users', 'household_people', 'activity_history'] as $table) {
            $this->assertStringNotContainsString($secret, (string) json_encode(DB::table($table)->get()), $table);
        }
    }
}
