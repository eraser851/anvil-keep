<?php

namespace App\Http\Middleware;

use App\People\People;
use App\People\RefusedByRole;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * What each role may ask for (Keep 0.7, plan section B): 403 for the rest,
 * before any row is looked up, so the answer says nothing about which rows
 * exist; a page says it in words (App\Http\RefusalPage). It is used in two ways:
 *
 *  - on the whole "web" group, with no mark: a viewer's request that is not a
 *    GET is refused, on Keep's pages and the shared packages', but for the few
 *    in A_VIEWER_MAY;
 *  - on a route, as "people:change" (a GET that only leads to a change: a
 *    form, a confirm page, a step of an import), "people:files" (it opens
 *    files kept in the vault) or "people:owner" (the owner's alone).
 *
 * The shared platform's owner-only pages have their own gates, unchanged.
 * tests/Support/HouseholdPeople/permissions.php says what every route
 * answers, and a route it doesn't name fails a test.
 */
final class RefusesByRole
{
    /**
     * What a viewer may send: signing in and out, the app lock, their own
     * appearance, their own first password, and a year-end package (its
     * controller refuses the documents), which changes no figure and is recorded
     * as made by them.
     */
    private const A_VIEWER_MAY = [
        'login.store', 'logout', 'lock.unlock', 'lock.now',
        'appearance.update', 'appearance.use-everyone',
        'first-sign-in.*',
        'taxes.package.make',
    ];

    public function __construct(private readonly People $people) {}

    public function handle(Request $request, Closure $next, ?string $mark = null): Response
    {
        $user = $request->user();

        // Not signed in: "auth" has sent them to sign in, or the page is for anyone.
        if ($user === null) {
            return $next($request);
        }

        if ($mark === null && ($request->isMethodSafe() || $request->route()?->isFallback || $request->routeIs(...self::A_VIEWER_MAY))) {
            return $next($request);
        }

        $role = $this->people->role($user);

        $may = $role !== null && match ($mark) {
            null, 'change' => $role->mayChange(),
            'files' => $role->mayOpenFiles(),
            'owner' => $role->mayManageHousehold(),
            default => throw new InvalidArgumentException("Unknown mark: people:{$mark}."),
        };

        if (! $may) {
            throw new RefusedByRole($role, $mark);
        }

        return $next($request);
    }
}
