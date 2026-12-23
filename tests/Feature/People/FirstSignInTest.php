<?php

namespace Tests\Feature\People;

use Anvil\Platform\SettingsStore;
use App\Http\Middleware\AdmitsHouseholdPeople;
use App\Models\User;
use App\People\People;
use App\People\Role;
use App\Support\KeepException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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

        // Until the page for it is built, everything is refused; with it, everything leads there.
        $this->ask('GET', '/')->assertForbidden();
        $this->ask('GET', '/settings/about')->assertForbidden();
        $this->ask('POST', '/accounts')->assertForbidden();
        $this->withTheChooseAPasswordPage();
        $this->ask('GET', '/')->assertRedirect('/choose-for-the-test');
        $this->ask('POST', '/transactions')->assertRedirect('/choose-for-the-test');
        $this->ask('GET', '/choose-for-the-test')->assertOk();

        $this->assertRefused('12 characters', fn () => $this->people()->choosePassword($person->user, 'too short', session()->driver()));
        $this->assertRefused('too long', fn () => $this->people()->choosePassword($person->user, str_repeat('é', 37), session()->driver()));
        $this->assertRefused('That is the one-time code', fn () => $this->people()->choosePassword($person->user, $typed, session()->driver()));

        $before = session()->getId();
        $this->people()->choosePassword($person->user, 'a password of my own', session()->driver());
        $this->assertNotSame($before, session()->getId(), 'A new session identity.');
        $this->ask('GET', '/')->assertOk();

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
        $this->withTheChooseAPasswordPage();

        $this->travelTo('2026-10-26 14:59:59');
        $this->signIn('noor', $code->plain());
        $this->ask('GET', '/')->assertRedirect('/choose-for-the-test');

        // Signed in in time, and still not chosen when it runs out: signed out.
        $this->travelTo('2026-10-26 15:00:00');
        $this->ask('GET', '/choose-for-the-test')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get('/login')->assertSee('This code has run out.');
    }

    public function test_a_code_after_48_hours_opens_nothing(): void
    {
        [$person, $code] = $this->people()->add('Noor Haddad', 'noor', Role::Member);
        $this->travelTo('2026-10-26 15:00:00');

        $this->signIn('noor', $code->plain());
        $this->ask('GET', '/')->assertRedirect(route('login'));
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
        $this->withTheChooseAPasswordPage();
        $this->ask('GET', '/choose-for-the-test')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->signIn('sam@example.test', HouseholdRoles::PASSWORD)->assertSessionHasErrors('email');
        $this->signIn('sam@example.test', $code->plain());
        $this->ask('GET', '/')->assertRedirect('/choose-for-the-test');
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
    private function ask(string $method, string $uri): TestResponse
    {
        Auth::forgetGuards();

        return $this->call($method, $uri);
    }

    /** The page order step 3's screens will add, as a route of this test's own. */
    private function withTheChooseAPasswordPage(): void
    {
        Route::middleware(['web', 'auth'])->get('/choose-for-the-test', static fn () => 'Choose your password')->name(AdmitsHouseholdPeople::CHOOSE_PASSWORD);
        Route::getRoutes()->refreshNameLookups();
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
