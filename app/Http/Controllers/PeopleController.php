<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\WhatTheyDid;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\HistoryEntry;
use App\Models\HouseholdPerson;
use App\Models\User;
use App\People\OneTimeCode;
use App\People\People;
use App\People\Role;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Settings › People (Keep 0.7, plan section B; mockups people, person-add,
 * person-code, person-edit and person-activity): the owner's alone (every
 * route is marked "people:owner").
 *
 * A one-time code is the answer to the form that made it, and is kept nowhere
 * else: there is no redirect that would carry it in an address or in the
 * session, and the browser is told not to store the page. Loading that page
 * again sends the form again, which never shows the same code.
 */
class PeopleController extends Controller
{
    use RefusesPlainly;

    /** In the session: the last history entry the owner was told about. */
    private const TOLD = 'people.told';

    public function __construct(private readonly People $people) {}

    public function index(Session $session): View
    {
        $everyone = HouseholdPerson::query()->with('user')->orderBy('id')->get();
        $listed = $everyone->whereNull('removed_at')->values();

        return view('people.index', [
            'owner' => $this->people->owner(),
            'people' => $listed,
            'removed' => $everyone->whereNotNull('removed_at')->values(),
            'canSignIn' => 1 + $listed->filter->maySignIn()->count(),
            'lastSignedIn' => $this->lastSignedIn(),
            'chose' => $this->choseSincePeopleWasOpened($session),
            'now' => CarbonImmutable::instance(Clock::utc()),
        ]);
    }

    public function create(): View
    {
        return view('people.create');
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.People::MAX_NAME],
            'sign_in_name' => ['required', 'string', 'max:'.People::MAX_SIGN_IN_NAME],
            'role' => ['required', Rule::in(self::roles())],
        ], [
            'name.required' => 'Enter a name.',
            'name.max' => 'Use a name of '.People::MAX_NAME.' characters or fewer.',
            'sign_in_name.required' => 'Enter a sign-in name.',
            'sign_in_name.max' => 'Use a sign-in name of '.People::MAX_SIGN_IN_NAME.' characters or fewer.',
            'role.*' => 'Choose a role.',
        ]);

        try {
            [$person, $code] = $this->people->add($data['name'], $data['sign_in_name'], Role::from($data['role']));
        } catch (KeepException $e) {
            return redirect()->route('people.create')->withInput()->withErrors(['sign_in_name' => $e->getMessage()]);
        }

        return $this->codePage($person, $code, 'Add a person', "{$person->user->name} was added as a {$person->role->value}.", 'Hand them the code below.');
    }

    public function edit(HouseholdPerson $person): View
    {
        return view('people.edit', [
            'person' => $person->load('user'),
            'owner' => $this->people->owner(),
            'lastSignedIn' => $this->lastSignedIn($person->user_id)[$person->user_id] ?? null,
            'now' => CarbonImmutable::instance(Clock::utc()),
        ]);
    }

    public function update(Request $request, HouseholdPerson $person): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(self::roles())]], ['role.*' => 'Choose a role.']);
        $role = Role::from($data['role']);
        $was = $person->role;
        $this->people->changeRole($person, $role);

        return redirect()->route('people.index')->with('status', $was === $role ? "{$person->user->name} is a {$role->value} already." : "{$person->user->name} is now a {$role->value}.")
            ->with('status_detail', $was === $role ? 'Nothing changed.' : 'It counts from the next page they open.');
    }

    /** A new code for a forgotten password. */
    public function code(HouseholdPerson $person): Response|RedirectResponse
    {
        $before = $person->must_choose_password ? 'The code they had before no longer works.' : 'Their old password no longer works, and they were signed out everywhere.';

        return $this->giveCode($person, fn (): OneTimeCode => $this->people->newCode($person), "{$person->user->name} has a new one-time code.", $before);
    }

    /** Someone turned off, or removed, may sign in again. */
    public function turnOn(HouseholdPerson $person): Response|RedirectResponse
    {
        return $this->giveCode($person, fn (): OneTimeCode => $this->people->turnOn($person), "{$person->user->name} is turned on again.", 'Hand them the code below: their old password no longer works.');
    }

    public function turnOff(HouseholdPerson $person): RedirectResponse
    {
        $this->people->turnOff($person);

        return redirect()->route('people.index')->with('status', "{$person->user->name} is turned off.")
            ->with('status_detail', 'They were signed out everywhere and can\'t sign in, until you turn them on again with a new code.');
    }

    public function destroy(HouseholdPerson $person): RedirectResponse
    {
        $this->people->remove($person);

        return redirect()->route('people.index')->with('status', "{$person->user->name} was removed.")
            ->with('status_detail', 'They were signed out everywhere and can\'t sign in. They are under “Removed” below, and their name stays in the history.');
    }

    /** What they did: the person's history by day. */
    public function history(Request $request, HouseholdPerson $person): View
    {
        $before = $request->query('before');
        $before = is_string($before) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $before) === 1 && checkdate((int) substr($before, 5, 2), (int) substr($before, 8, 2), (int) substr($before, 0, 4)) ? $before : null;

        return view('people.history', ['person' => $person->load('user'), 'before' => $before] + WhatTheyDid::of($person, $before));
    }

    private function giveCode(HouseholdPerson $person, callable $make, string $done, string $detail): Response|RedirectResponse
    {
        try {
            $code = $make();
        } catch (KeepException $e) {
            return redirect()->route('people.edit', $person)->withErrors(['form' => $e->getMessage()]);
        }

        return $this->codePage($person, $code, $person->user->name, $done, $detail);
    }

    private function codePage(HouseholdPerson $person, OneTimeCode $code, string $heading, string $done, string $detail): Response
    {
        return response()->view('people.code', ['person' => $person, 'code' => $code, 'heading' => $heading, 'done' => $done, 'detail' => $detail], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * When each person last signed in, from the history.
     *
     * @return array<int, CarbonImmutable> by user id
     */
    private function lastSignedIn(?int $userId = null): array
    {
        return HistoryEntry::query()->toBase()->where('subject_type', 'person')->where('action', Action::PERSON_SIGNED_IN)
            ->when($userId !== null, static fn ($q) => $q->where('subject_id', $userId))
            ->groupBy('subject_id')->selectRaw('subject_id, max(happened_at) as last')->get()
            ->mapWithKeys(static fn (object $row): array => [(int) $row->subject_id => CarbonImmutable::parse((string) $row->last, 'UTC')])->all();
    }

    /**
     * Who chose a password in place of their code since the owner last opened
     * this page, or in the last 48 hours: said once.
     *
     * @return list<string>
     */
    private function choseSincePeopleWasOpened(Session $session): array
    {
        $entries = HistoryEntry::query()->where('action', Action::PERSON_PASSWORD_CHOSEN)
            ->where('happened_at', '>=', Clock::utc()->subHours(People::CODE_HOURS))
            ->where('id', '>', (int) $session->get(self::TOLD, 0))->orderBy('id')->get();

        if ($entries->isNotEmpty()) {
            $session->put(self::TOLD, $entries->last()->id);
        }

        return User::query()->whereKey($entries->pluck('subject_id')->unique()->all())->orderBy('id')->pluck('name')->all();
    }

    /** @return list<string> the two a person can be given */
    private static function roles(): array
    {
        return [Role::Member->value, Role::Viewer->value];
    }
}
