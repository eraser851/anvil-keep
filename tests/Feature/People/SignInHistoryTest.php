<?php

namespace Tests\Feature\People;

use App\History\Action;
use App\History\Describe;
use App\Models\HistoryEntry;
use App\Models\Rule;
use App\Models\User;
use App\People\People;
use App\People\Role;
use App\Rules\RuleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * Sign-ins and what happened to each person, in the history (Keep 0.7, H8;
 * "Done when › The history"): every entry names a person or what started it,
 * and a failed sign-in never records a password.
 */
class SignInHistoryTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;
    use StartsSignedOut;

    private const WRONG = 'not-the-password-7741';

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = HouseholdRoles::make();
    }

    public function test_signing_in_and_out_and_failing(): void
    {
        $this->signIn('luis@example.test', HouseholdRoles::PASSWORD);
        $this->post('/logout');
        $this->signIn('luis@example.test', self::WRONG);
        $this->signIn('elena@example.test', HouseholdRoles::PASSWORD);
        $this->signIn('nobody-here', self::WRONG);

        $luis = $this->users['luis']->id;
        $this->assertSame([
            [Action::PERSON_SIGNED_IN, $luis, $luis, ['name' => 'Luis Moreno']],
            [Action::PERSON_SIGNED_OUT, $luis, $luis, ['name' => 'Luis Moreno']],
            [Action::PERSON_SIGN_IN_FAILED, null, $luis, ['typed' => 'luis@example.test']],
            [Action::PERSON_SIGN_IN_FAILED, null, $this->users['elena']->id, ['typed' => 'elena@example.test']],
            [Action::PERSON_SIGN_IN_FAILED, null, null, ['typed' => 'nobody-here']],
        ], HistoryEntry::query()->orderBy('id')->get()->map(fn (HistoryEntry $e): array => [$e->action, $e->user_id === null ? null : (int) $e->user_id, $e->subject_id, $e->new_values])->all());

        $this->assertNoPassword(self::WRONG, HouseholdRoles::PASSWORD);
    }

    public function test_a_password_typed_as_the_name_too_is_left_out(): void
    {
        $this->signIn('My-Secret-Words', 'my-secret-words');

        $this->assertSame(['typed' => null], HistoryEntry::query()->sole()->new_values);
        $this->assertNoPassword('my-secret-words');
    }

    public function test_the_owners_sign_in_is_recorded_too(): void
    {
        $this->signIn('dana@example.test', HouseholdRoles::PASSWORD)->assertRedirect(route('home'));

        $this->assertSame(Action::PERSON_SIGNED_IN, HistoryEntry::query()->sole()->action);
    }

    /** A restore during setup needs an empty database, so nothing is written before there is an account. */
    public function test_nothing_is_kept_before_anyone_has_an_account(): void
    {
        DB::table('household_people')->delete();
        DB::table('users')->delete();
        $this->signIn('dana@example.test', self::WRONG);

        $this->assertSame(0, HistoryEntry::query()->count());
    }

    /** One of everything step 3 records, in the order a household would meet it. */
    public function test_every_entry_names_a_person_or_what_started_it(): void
    {
        $people = app(People::class);
        $this->travelTo('2026-10-24 15:00:00');
        $this->signIn('dana@example.test', HouseholdRoles::PASSWORD);
        [$noor, $code] = $people->add('Noor Haddad', 'noor', Role::Member);
        $this->post('/logout');

        $this->signIn('noor', $code->plain());
        $people->choosePassword($noor->user, 'a password of my own', session()->driver());
        $this->post('/logout');
        $this->signIn('noor', self::WRONG);

        $this->signIn('dana@example.test', HouseholdRoles::PASSWORD);
        $people->changeRole($noor, Role::Viewer);
        $late = $people->newCode($noor);
        $this->post('/logout');
        $this->travelTo('2026-10-27 15:00:00');
        $this->signIn('noor', $late->plain());

        $this->signIn('dana@example.test', HouseholdRoles::PASSWORD);
        $people->turnOff($noor);
        $people->turnOn($noor);
        $people->remove($noor);

        $entries = HistoryEntry::query()->orderBy('id')->get();
        $personActions = array_filter((new ReflectionClass(Action::class))->getConstants(), static fn (string $a): bool => str_starts_with($a, 'person.'));
        $this->assertSame([], array_values(array_diff($personActions, $entries->pluck('action')->all())), 'Every action about a person is in this script.');

        $said = [];
        foreach (Describe::entries($entries) as $i => $item) {
            $this->assertNotSame('', $item['started_by']);
            $this->assertSame($entries[$i]->user_id === null, $item['who'] === null);
            $said[] = $item['started_by'].': '.strip_tags((string) $item['text']);
        }

        $this->assertContains('Dana Moreno: Added Noor Haddad as a member, signing in as noor, with a one-time code.', $said);
        $this->assertContains('Noor Haddad: Signed in with a one-time code.', $said);
        $this->assertContains('Noor Haddad: Chose a password in place of the one-time code.', $said);
        $this->assertContains('Someone not signed in: A sign-in as noor failed.', $said);
        $this->assertContains('Dana Moreno: Changed Noor Haddad from a member to a viewer.', $said);
        $this->assertContains('Noor Haddad: Used a one-time code that had run out, and was not let in.', $said);
        $this->assertContains('Dana Moreno: Turned off Noor Haddad: signed out everywhere, and no signing in.', $said);
        $this->assertNoPassword(self::WRONG, 'a password of my own', $code->plain(), $late->plain(), HouseholdRoles::PASSWORD);
    }

    public function test_what_a_rule_did_while_a_file_came_in_says_whose_import(): void
    {
        $this->actingAs($this->users['luis']);
        $account = $this->account();
        $rule = app(RuleService::class)->add(['match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CORNER CAFE', 'set_category_id' => $this->starter('Food › Dining out')->id]);
        $this->imports()->commit($this->ofx($account, [['2026-10-05', '-6.50', 'CORNER CAFE 12', 'a1'], ['2026-10-06', '-8.00', 'BAGEL CART', 'a2']]));

        // Run again later by Dana, on what was imported: hers, and not said to be during an import.
        $this->actingAs($this->users['dana']);
        app(RuleService::class)->update($rule, ['match_text' => 'BAGEL CART']);
        app(RuleService::class)->applyToPast($rule->refresh());

        $said = array_map(static fn (array $i): string => $i['started_by'].': '.strip_tags((string) $i['text']), Describe::entries(HistoryEntry::query()->where('action', Action::TRANSACTION_BY_RULE)->orderBy('id')->get()));
        $this->assertCount(2, $said);
        $this->assertStringStartsWith('Luis Moreno: By the rule ', $said[0]);
        $this->assertStringContainsString(", during Luis Moreno's import: category set to Food › Dining out", html_entity_decode($said[0], ENT_QUOTES));
        $this->assertStringStartsWith('Dana Moreno: By the rule ', $said[1]);
        $this->assertStringNotContainsString('during', $said[1]);
    }

    private function signIn(string $name, string $password): mixed
    {
        Auth::forgetGuards();
        session()->flush();

        return $this->from('/login')->post('/login', ['email' => $name, 'password' => $password]);
    }

    private function assertNoPassword(string ...$passwords): void
    {
        $history = strtolower((string) json_encode(DB::table('activity_history')->get()));

        foreach ($passwords as $password) {
            $this->assertStringNotContainsString(strtolower($password), $history);
        }
    }
}
