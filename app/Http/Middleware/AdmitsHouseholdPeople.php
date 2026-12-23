<?php

namespace App\Http\Middleware;

use Anvil\Core\Clock;
use App\Models\User;
use App\People\People;
use App\People\SignInMark;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether the person signed in may still use Keep (Keep 0.7, plan section B),
 * on every page with a session: Keep's own, the shared platform's and the UI
 * package's. It runs before the app lock and before any row is looked up.
 *
 *  - Turned off, removed, or none of the household's people: signed out within
 *    this one request, and sent to sign in.
 *  - A session from before the person's password was replaced: the same.
 *  - Signed in with a one-time code: past its 48 hours, signed out and told
 *    so; otherwise nothing opens but choosing a password, the app lock and
 *    signing out.
 *
 * A page that needs no sign-in (the sign-in page, one that doesn't exist)
 * is answered as for anyone not signed in.
 */
final class AdmitsHouseholdPeople
{
    /** The page where a person who signed in with a code chooses a password. */
    public const CHOOSE_PASSWORD = 'first-sign-in.show';

    /** Flashed for the page "This code has run out": when it ended, in UTC. */
    public const CODE_ENDED = 'people.code_ended';

    private const OPEN_WITH_A_CODE = ['first-sign-in.*', 'lock.*', 'logout'];

    public function __construct(private readonly People $people) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->hasSession() ? $request->user() : null;

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($this->people->role($user) === null) {
            return $this->signOut($request, $next, 'You were signed out. To sign in again, ask the person who looks after this household\'s Keep.');
        }

        $person = $this->people->person($user);

        if ($person === null) {
            return $next($request);
        }

        if (! SignInMark::holds($request->session(), $user, $person)) {
            return $this->signOut($request, $next, 'You were signed out, because your password was replaced. Sign in with the new one.');
        }

        if ($person->codeRanOut(CarbonImmutable::instance(Clock::utc()))) {
            return $this->signOut($request, $next, null, $person->code_expires_at?->utc()->toDateTimeString());
        }

        if ($person->must_choose_password && ! $request->routeIs(...self::OPEN_WITH_A_CODE)) {
            abort_if($request->expectsJson(), 403);

            return redirect()->route(self::CHOOSE_PASSWORD);
        }

        return $next($request);
    }

    /**
     * @param  string|null  $why  for the sign-in page; null for a code that ran out, which has a page of its own
     * @param  string|null  $codeEnded  when it did
     */
    private function signOut(Request $request, Closure $next, ?string $why, ?string $codeEnded = null): Response
    {
        $session = $request->session();
        $cameFrom = $session->previousUrl();

        Auth::guard('web')->logoutCurrentDevice();
        $session->invalidate();
        $session->regenerateToken();

        if (! in_array('auth', $request->route()?->gatherMiddleware() ?? [], true)) {
            // So that the sign-in form, sent with a mistake in it, still goes back to its own page.
            if ($cameFrom !== null) {
                $session->setPreviousUrl($cameFrom);
            }

            return $next($request);
        }

        return match (true) {
            $request->expectsJson() => response()->json(['message' => 'Unauthenticated.'], 401),
            $why === null => redirect()->route('first-sign-in.expired')->with(self::CODE_ENDED, $codeEnded),
            default => redirect()->route('login')->withErrors(['email' => $why]),
        };
    }
}
