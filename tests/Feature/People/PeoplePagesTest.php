<?php

namespace Tests\Feature\People;

use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\HouseholdPerson;
use App\Models\User;
use App\People\OneTimeCode;
use App\People\People;
use App\People\Role;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * Settings › People (Keep 0.7, order step 3): the pages, and a one-time code
 * that is shown once and is nowhere else. What the services do is
 * PeopleTest's, and who may open the pages is PermissionsMatrixTest's.
 */
class PeoplePagesTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-24 15:00:00');
        $this->users = HouseholdRoles::make();
        $this->actingAs($this->users['dana']);
    }

    public function test_the_list_and_what_each_role_can_do(): void
    {
        $page = $this->get('/settings/people')->assertOk()
            ->assertSee('4 people, 3 can sign in')
            ->assertSee('You. The owner is the account made at setup.')
            ->assertSee('Keep sends no email. When you add a person you get a one-time code, and you hand it to them yourself.')
            ->assertSee('Removing a person keeps their name in the history');
        $xpath = $this->xpath($this->htmlDocument((string) $page->getContent()));
        $rows = [];

        foreach ($xpath->query('//table[contains(@class, "txn-table")]/tbody/tr') as $row) {
            $rows[] = array_map(static fn ($cell): string => trim((string) preg_replace('/\s+/', ' ', $cell->textContent)), iterator_to_array($xpath->query('.//th|.//td', $row)));
        }

        $people = array_map(static fn (User $u): string => $u->email, $this->users);
        $this->assertSame([
            ['Dana MorenoYou. The owner is the account made at setup.', $people['dana'], 'Owner', '—', '—'],
            ['Luis Moreno', $people['luis'], 'Member', 'Not yet', 'Change Luis Moreno · What they did, Luis Moreno'],
            ['Sam Moreno', $people['sam'], 'Viewer', 'Not yet', 'Change Sam Moreno · What they did, Sam Moreno'],
            ['Elena Moreno', $people['elena'], 'Viewer, turned off', 'Not yet', 'Change Elena Moreno · What they did, Elena Moreno'],
        ], $rows);

        $roles = trim((string) preg_replace('/\s+/', ' ', $xpath->query('//table[contains(@class, "report-table")]/tbody')->item(0)->textContent));
        $this->assertSame("Owner Everything Everything, and the household's settings: People, Backups, Updates, Export, Security, General, Household and the documents passphrase Member Everything Accounts, transactions, imports, budgets, rules, plans and taxes; not the household's settings Viewer Everything except the files in the vault Nothing, apart from their own password and appearance", preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $roles));
    }

    public function test_only_the_owner_so_far(): void
    {
        HouseholdPerson::query()->delete();

        $this->get('/settings/people')->assertOk()
            ->assertSee('Only you so far')
            ->assertSee('Add the people who share this household\'s money. Each signs in with their own password, and every change says who made it.', false)
            ->assertSee('What each role can do')
            ->assertDontSee('People in this household');
    }

    public function test_people_is_in_the_settings_list_for_the_owner_alone(): void
    {
        $link = '//nav[@aria-label="Settings"]//a[contains(@href, "/settings/people")]';

        foreach (['dana' => 1, 'luis' => 0, 'sam' => 0] as $who => $count) {
            Auth::forgetGuards();
            $xpath = $this->xpath($this->htmlDocument((string) $this->actingAs($this->users[$who])->get('/settings/about')->assertOk()->getContent()));
            $this->assertSame($count, $xpath->query($link)->length, $who);
            $this->assertStringContainsString(['dana' => 'Owner', 'luis' => 'Member', 'sam' => 'Viewer'][$who], $xpath->query('//aside')->item(0)->textContent);
        }
    }

    public function test_adding_a_person_shows_their_code_once_and_keeps_it_nowhere(): void
    {
        $logged = [];
        Event::listen(static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        $form = ['name' => 'Noor Haddad', 'sign_in_name' => 'Noor', 'role' => 'viewer'];
        $page = $this->post('/settings/people', $form)->assertOk()
            ->assertSee('Noor Haddad was added as a viewer.')
            ->assertSee("Noor's one-time code", false)
            ->assertSee('October 26, 2026')->assertSee('at 3:00 PM (48 hours)')
            ->assertHeaderMissing('Location');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $code = $this->codeOn($page);

        $noor = User::query()->where('email', 'noor')->sole();
        $this->assertTrue(Hash::check(OneTimeCode::read($code), $noor->password), 'The code on the page is the one that signs them in.');

        // Once: not in the session, the database, a log or the next page, and the same form again shows no code.
        $this->assertNowhere($code, $logged);
        $this->get('/settings/people')->assertOk()->assertSee('Noor Haddad')->assertSee('Has a one-time code, which works until October 26 at 3:00 PM.');
        $again = $this->from('/settings/people/new')->post('/settings/people', $form)->assertRedirect(route('people.create'));
        $this->assertStringNotContainsString($code, (string) $again->headers->get('Location'));
        $this->get('/settings/people/new')->assertSee('There is a problem.')->assertSee('Noor Haddad already signs in as noor. Choose another.');
        $this->assertNowhere($code, $logged);

        // Signing in with the plain name, and the owner hears once that a password was chosen.
        $this->post('/logout');
        Auth::forgetGuards();
        $this->post('/login', ['email' => 'noor', 'password' => $code])->assertSessionHasNoErrors();
        Auth::forgetGuards();
        $this->post('/first-sign-in', ['password' => 'a password of my own', 'password_confirmation' => 'a password of my own'])->assertRedirect(route('home'));
        $this->post('/logout');
        Auth::forgetGuards();
        $this->actingAs($this->users['dana'])->get('/settings/people')->assertSee('Noor Haddad has set a password.')->assertSee('Oct 24, 2026');
        $this->get('/settings/people')->assertDontSee('has set a password.');
    }

    public function test_what_adding_refuses(): void
    {
        foreach ([
            [['name' => '', 'sign_in_name' => 'noor', 'role' => 'viewer'], 'Name: Enter a name.'],
            [['name' => 'Noor', 'sign_in_name' => '', 'role' => 'viewer'], 'Sign-in name: Enter a sign-in name.'],
            [['name' => 'Noor', 'sign_in_name' => 'noor', 'role' => 'owner'], 'Role: Choose a role.'],
            [['name' => 'Noor', 'sign_in_name' => 'noor'], 'Role: Choose a role.'],
        ] as [$form, $why]) {
            $this->from('/settings/people/new')->post('/settings/people', $form)->assertRedirect('/settings/people/new');
            $this->get('/settings/people/new')->assertOk()->assertSee($why);
        }

        $this->assertSame(4, User::query()->count());
    }

    public function test_changing_a_person(): void
    {
        $luis = HouseholdRoles::person($this->users['luis']);
        $page = "/settings/people/{$luis->id}";
        $this->get($page)->assertOk()->assertSee('Added')->assertSee('not signed in yet')->assertSee('Stop Luis signing in')->assertSee('Remove Luis')
            ->assertSee('The owner can\'t be changed or removed here. The owner is Dana Moreno', false)->assertDontSee('Turn on with a new code');

        $this->put($page, ['role' => 'viewer'])->assertRedirect(route('people.index'));
        $this->get('/settings/people')->assertSee('Luis Moreno is now a viewer.');
        $this->put($page, ['role' => 'viewer'])->assertRedirect(route('people.index'));
        $this->get('/settings/people')->assertSee('Luis Moreno is a viewer already.');
        $this->from($page)->put($page, ['role' => 'owner'])->assertRedirect($page);
        $this->assertSame(Role::Viewer, $luis->refresh()->role);

        // A new code replaces the password; asking again makes another, and the last one is what works.
        $first = $this->codeOn($this->post("{$page}/code")->assertOk()->assertSee('Luis Moreno has a new one-time code.')->assertSee('Their old password no longer works'));
        $second = $this->codeOn($this->post("{$page}/code")->assertOk()->assertSee('The code they had before no longer works.'));
        $this->assertNotSame($first, $second);
        $this->assertTrue(Hash::check($second, $this->users['luis']->refresh()->password));
        $this->assertNowhere($second);

        $this->post("{$page}/turn-off")->assertRedirect(route('people.index'));
        $this->get('/settings/people')->assertSee('Luis Moreno is turned off.')->assertSee('Viewer, turned off');
        $this->get($page)->assertSee('Turn on with a new code')->assertSee('Remove Luis')->assertDontSee('Make a new code');
        $this->from($page)->post("{$page}/code")->assertRedirect(route('people.edit', $luis));
        $this->get($page)->assertSee('That didn\'t work', false);

        $third = $this->codeOn($this->post("{$page}/turn-on")->assertOk()->assertSee('Luis Moreno is turned on again.'));
        $this->assertTrue(Hash::check($third, $this->users['luis']->refresh()->password));
        $this->assertTrue($luis->refresh()->maySignIn());

        $this->delete($page)->assertRedirect(route('people.index'));
        $this->get('/settings/people')->assertSee('Luis Moreno was removed.')->assertSee('Removed (1)')->assertSee('3 people, 2 can sign in');
        $this->get($page)->assertSee('Turn on with a new code')->assertDontSee('Remove Luis');
        $this->post("{$page}/turn-on")->assertOk();
        $this->assertNull($luis->refresh()->removed_at);
        $this->assertNotNull(User::query()->find($this->users['luis']->id));
    }

    public function test_the_owner_and_someone_who_isnt_there_have_no_page(): void
    {
        $this->get('/settings/people/999999')->assertNotFound();
        $this->post('/settings/people/999999/code')->assertNotFound();
        $this->assertNull(HouseholdPerson::query()->where('user_id', $this->users['dana']->id)->first());
    }

    public function test_a_code_that_ran_out_is_said_on_the_list(): void
    {
        [$person] = app(People::class)->add('Noor Haddad', 'noor', Role::Member);
        $this->travel(49)->hours();

        $this->get('/settings/people')->assertSee('Their one-time code ran out. Make a new one.');
        $this->get("/settings/people/{$person->id}")->assertSee('The one-time code Noor was given ran out before a password was chosen.');
    }

    private function codeOn(TestResponse $page): string
    {
        $xpath = $this->xpath($this->htmlDocument((string) $page->getContent()));
        $groups = [];

        foreach ($xpath->query('//ol[@aria-label="The one-time code, in three groups of four"]/li') as $li) {
            $groups[] = (string) preg_replace('/^Group \d|\s+/', '', trim($li->textContent));
        }

        $this->assertCount(3, $groups);
        $code = implode('', $groups);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{12}$/D', $code);

        return $code;
    }

    /** @param  list<string>  $logged */
    private function assertNowhere(string $code, array $logged = []): void
    {
        $dump = json_encode(session()->all(), JSON_PARTIAL_OUTPUT_ON_ERROR).implode("\n", $logged);

        foreach (['users', 'household_people', 'activity_history', 'sessions'] as $table) {
            $dump .= json_encode(DB::table($table)->get(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        foreach ([$code, implode('-', str_split($code, 4)), implode(' ', str_split($code, 4))] as $as) {
            $this->assertStringNotContainsStringIgnoringCase($as, $dump);
        }

        $this->assertGreaterThan(0, HistoryEntry::query()->whereIn('action', [Action::PERSON_ADDED, Action::PERSON_CODE_MADE])->count());
    }
}
