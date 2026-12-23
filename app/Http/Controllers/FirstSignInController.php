<?php

namespace App\Http\Controllers;

use Anvil\Platform\SettingsStore;
use App\Http\Middleware\AdmitsHouseholdPeople;
use App\Models\User;
use App\People\People;
use App\Support\KeepException;
use App\Support\Show;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The first sign-in (Keep 0.7, plan section B; mockups first-sign-in and
 * first-sign-in-expired): the only page open to a person who signed in with a
 * one-time code, where they choose a password of their own; and the page a
 * code past its time leads to, once it has signed them out.
 */
class FirstSignInController extends Controller
{
    public function __construct(private readonly People $people, private readonly SettingsStore $settings) {}

    public function show(Request $request): View|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $person = $this->people->person($user);

        if ($person === null || ! $person->must_choose_password) {
            return redirect()->route('home');
        }

        return view('people.first-sign-in', ['person' => $person, 'owner' => $this->people->owner(), 'household' => $this->settings->business()['name'] ?? null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed'],
        ], [
            'password.required' => 'Choose a password.',
            'password.confirmed' => 'The two passwords are not the same. Type the same password in both boxes.',
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->people->choosePassword($user, $data['password'], $request->session());
        } catch (KeepException $e) {
            return redirect()->route('first-sign-in.show')->withErrors(['password' => $e->getMessage()]);
        }

        return redirect()->route('home')->with('status', 'Your password is set.')->with('status_detail', 'The one-time code no longer works.');
    }

    /** Nothing of the household but to the person whose code it was, right after it signed them out. */
    public function expired(Request $request): View|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('home');
        }

        $ended = $request->session()->get(AdmitsHouseholdPeople::CODE_ENDED);

        return view('people.code-ran-out', [
            'ended' => is_string($ended) ? Show::endedAt(CarbonImmutable::parse($ended, 'UTC')) : null,
            'owner' => is_string($ended) ? $this->people->owner() : null,
            'household' => is_string($ended) ? $this->settings->business()['name'] ?? null : null,
        ]);
    }
}
