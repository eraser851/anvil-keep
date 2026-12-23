<?php

namespace Tests\Feature\People;

use Anvil\Platform\SettingsStore;
use App\Models\User;
use App\People\People;
use App\People\Role;
use App\Support\KeepException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * Signing in as one of the household's people, on the shared platform's own
 * sign-in page (Keep 0.7, plan section B, "Done when › People"): a one-time
 * code works once and not after 48 hours, and a person turned off is signed
 * out within one request. Each request reads the person again, as in life.
 */
class FirstSignInTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-24 15:00:00');
        $this->users = HouseholdRoles::make();
    }

    public function test_a_code_opens_nothing_but_choosing_a_password_and_then_stops_working(): void
    {
        [$person, $code] = $this->people()->add('Noor Haddad', 'noor', Role::Member);
        $typed = Str::lower(implode(' ', $code->groups()));

        $this->signIn('Noor', $typed)->assertRedirect(route('home'));
        $this->assertSame($person->user_id, Auth::id());

        // Every page leads to the one where a password is chosen, and so does a change.
        foreach ([['GET', '/'], ['GET', '/settings/about'], ['GET', '/taxes'], ['POST', '/accounts'], ['POST', '/transactions']] as [$method, $uri]) {
            $this->ask($method, $uri)->assertRedirect(route('first-sign-in.show'));
        }
        $this->ask('GET', '/lock/status', json: true)->assertOk();
        $this->ask('GET', '/spending', json: true)->assertForbidden();
        $this->ask('GET', '/first-sign-in')->assertOk()
            ->assertSee('Choose your password, Noor')->assertSee('the one-time code Dana Moreno gave you')
            ->assertDontSee('Main')->assertDontSee($code->plain());

        foreach (['too short' => 'Use a password of 12 characters or more.', str_repeat('é', 37) => 'That password is too long.', $typed => 'That is the one-time code. Choose a password of your own.', '' => 'Choose a password.'] as $password => $why) {
            $this->choose($password)->assertRedirect(route('first-sign-in.show'));
            $this->ask('GET', '/first-sign-in')->assertOk()->assertSee($why);
        }
        $this->choose('a password of my own', 'a password of my one')->assertSessionHasErrors(['password' => 'The two passwords are not the same. Type the same password in both boxes.']);
        $this->ask('GET', '/first-sign-in')->assertDontSee('a password of my');

        $before = session()->getId();
        $this->choose('a password of my own')->assertRedirect(route('home'));
        $this->assertNotSame($before, session()->getId(), 'A new session identity.');
        $this->ask('GET', '/')->assertOk()->assertSee('Your password is set.');

        // Nothing waits any more: the page and its form lead to Home and to nothing changed.
        $this->ask('GET', '/first-sign-in')->assertRedirect(route('home'));
        $this->choose('some other password')->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('a password of my own', $person->user->refresh()->password));

        // The code is used up, on the page and for the service.
        $this->ask('POST', '/logout');
        $this->signIn('noor', $code->plain())->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertRefused('used already', fn () => $this->people()->choosePassword($person->user, 'another password of mine', session()->driver()));
        $this->signIn('noor', 'a password of my own')->assertRedirect(route('home'));
        $this->ask('GET', '/')->assertOk();
    }

    public function test_a_code_works_until_its_48_hours_are_up(): void
    {
        [, $code] = $this->people()->add('Noor Haddad', 'noor', Role::Member);

        $this->travelTo('2026-10-26 14:59:59');
        $this->signIn('noor', $code->plain());
        $this->ask('GET', '/')->assertRedirect('/first-sign-in');

        // Signed in in time, and still not chosen when it runs out: signed out.
        $this->travelTo('2026-10-26 15:00:00');
        $this->ask('GET', '/first-sign-in')->assertRedirect(route('first-sign-in.expired'));
        $this->assertGuest();
        $this->get('/first-sign-in/code-ran-out')->assertOk()->assertSee('This code has run out')
            ->assertSee('One-time codes work for 48 hours, and this one ended on October 26 at 3:00 PM.')
            ->assertSee('Ask Dana Moreno, who looks after this household\'s Keep, for a new code.', false);

        // Said once, to them: the address alone says nothing of the household.
        $this->get('/first-sign-in/code-ran-out')->assertOk()->assertSee('One-time codes work for 48 hours.')->assertDontSee('Dana')->assertDontSee('ended on');
        $this->actingAs($this->users['dana'])->get('/first-sign-in/code-ran-out')->assertRedirect(route('home'));
    }

    public function test_a_code_after_48_hours_opens_nothing(): void
    {
        [$person, $code] = $this->people()->add('Noor Haddad', 'noor', Role::Member);
        $this->travelTo('2026-10-26 15:00:00');

        $this->signIn('noor', $code->plain());
        $this->ask('GET', '/')->assertRedirect(route('first-sign-in.expired'));
        $this->assertGuest();
        $this->assertRefused('run out', fn () => $this->people()->choosePassword($person->user, 'a password of my own', session()->driver()));
        $this->assertTrue($person->refresh()->must_choose_password);
    }

    public function test_a_turned_off_person_is_signed_out_within_one_request(): void
    {
        foreach (['GET /' => ['GET', '/'], 'a change' => ['POST', '/accounts'], 'a shared page' => ['GET', '/settings/about']] as $what => [$method, $uri]) {
            $luis = HouseholdRoles::person($this->users['luis']);
            $this->signIn('luis@example.test', HouseholdRoles::PASSWORD);
            $this->ask('GET', '/')->assertOk();

            $this->people()->turnOff($luis);
            $this->ask($method, $uri)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->get('/login')->assertOk()->assertSee('You were signed out.');
            $this->signIn('luis@example.test', HouseholdRoles::PASSWORD)->assertSessionHasErrors('email');
            $this->assertFalse(Auth::check(), $what);

            // Back as they were, for the next of the three.
            $this->people()->turnOn($luis);
            $luis->user->forceFill(['password' => Hash::make(HouseholdRoles::PASSWORD)])->save();
            $luis->forceFill(['must_choose_password' => false, 'code_expires_at' => null])->save();
        }

        $this->signIn('elena@example.test', HouseholdRoles::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_request_for_json_from_someone_turned_off_is_401(): void
    {
        $this->actingAs($this->users['elena'])->getJson('/lock/status')->assertUnauthorized();
    }

    /** Whatever keeps the sessions, a new code ends one signed in with the old password; it can't be used to choose a new one. */
    public function test_a_new_code_signs_the_person_out_everywhere(): void
    {
        $this->signIn('sam@example.test', HouseholdRoles::PASSWORD);
        $this->ask('GET', '/')->assertOk();

        $code = $this->people()->newCode(HouseholdRoles::person($this->users['sam']));
        $this->ask('GET', '/first-sign-in')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->signIn('sam@example.test', HouseholdRoles::PASSWORD)->assertSessionHasErrors('email');
        $this->signIn('sam@example.test', $code->plain());
        $this->ask('GET', '/')->assertRedirect('/first-sign-in');
    }

    /** A session with no mark (made before 0.7) goes on; never while a code waits. */
    public function test_a_session_from_before_the_mark(): void
    {
        $this->actingAs($this->users['sam'])->get('/')->assertOk();
        session()->flush();
        $this->people()->newCode(HouseholdRoles::person($this->users['sam']));
        $this->actingAs($this->users['sam']->refresh())->get('/')->assertRedirect(route('login'));
    }

    /** Locked, a viewer's change goes to the lock page, as anyone's does: nothing of the household shows. */
    public function test_the_app_lock_comes_before_the_role(): void
    {
        app(SettingsStore::class)->updateLockMinutes(5);
        $this->signIn('sam@example.test', HouseholdRoles::PASSWORD);
        $this->ask('GET', '/')->assertOk();
        $this->ask('POST', '/lock/now')->assertRedirect(route('lock.show'));

        $this->ask('POST', '/accounts/999999/archive')->assertRedirect(route('lock.show'));
        $this->ask('GET', '/accounts/999999')->assertRedirect(route('lock.show'));
    }

    private function people(): People
    {
        return app(People::class);
    }

    private function signIn(string $name, string $password): TestResponse
    {
        Auth::forgetGuards();

        return $this->from('/login')->post('/login', ['email' => $name, 'password' => $password]);
    }

    /** One request, with the person read from the database again. */
    private function ask(string $method, string $uri, bool $json = false): TestResponse
    {
        Auth::forgetGuards();

        return $json ? $this->json($method, $uri) : $this->call($method, $uri);
    }

    private function choose(string $password, ?string $again = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->from('/first-sign-in')->post('/first-sign-in', ['password' => $password, 'password_confirmation' => $again ?? $password]);
    }

    private function assertRefused(string $words, callable $do): void
    {
        try {
            $do();
        } catch (KeepException $e) {
            $this->assertStringContainsString($words, $e->getMessage());

            return;
        }

        $this->fail('It went through.');
    }
}
