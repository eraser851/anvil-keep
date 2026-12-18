<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * The permissions matrix, walked (Keep 0.7 plan, section B, "Done when ›
 * People"; order step 2): one request to every route of Keep, the platform
 * and the UI package, as each of the fixture's people, against the outcome
 * HouseholdPeople/permissions.php gives that route's rule.
 *
 * The owner and the signed-out columns hold today, so they run with the suite.
 * The member, viewer and turned-off columns need 0.7's roles (a Keep table of
 * people and one Keep middleware, order step 3): until then a viewer's change
 * is not refused and a turned-off person is not signed out, so they fail and
 * sit in the "ahead-0.7" group, which phpunit.xml leaves out. Order step 3
 * removes that exclusion and these three attributes.
 *
 * The people are made as step 3 will keep them (plan section F): a row in
 * users for each, the owner first (Owner::is), and for the others a row in
 * household_people once that table exists. Step 3 may adjust that one helper
 * to its own columns.
 */
class PermissionsMatrixTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;

    public function test_the_owner_column(): void
    {
        $this->assertColumn('owner');
    }

    public function test_the_signed_out_column(): void
    {
        $this->assertColumn('signed_out');
    }

    #[Group('ahead-0.7')]
    public function test_the_member_column(): void
    {
        $this->assertColumn('member');
    }

    #[Group('ahead-0.7')]
    public function test_the_viewer_column(): void
    {
        $this->assertColumn('viewer');
    }

    #[Group('ahead-0.7')]
    public function test_the_turned_off_column(): void
    {
        $this->assertColumn('turned_off');
    }

    private function assertColumn(string $role): void
    {
        $matrix = PermissionsMatrix::matrix();
        $person = $this->household()[$role];
        $routes = PermissionsMatrix::routes();
        $this->assertSame([], array_values(array_diff(array_keys($routes), array_keys($matrix['routes']))), 'Routes with no row: see PermissionsMatrixFileTest.');

        foreach ($matrix['stub'] as $key) {
            $routes[$key]->uses(static fn () => response('', 204));
        }

        $wrong = [];
        foreach ($routes as $key => $route) {
            $rule = $matrix['routes'][$key];
            $expected = $matrix['rules'][$rule][$role];
            [$method] = explode(' ', $key);

            if ($person !== null) {
                // Again before each request: signing out (POST /logout) forgets the person.
                $this->actingAs($person);
            }
            $uri = $this->uriFor($route->uri());
            $verb = $method === 'ANY' ? 'GET' : $method;
            $this->assertSame($route, app('router')->getRoutes()->match(Request::create($uri, $verb)), "{$key}: {$uri} reaches another route.");
            $response = $this->from('/matrix-came-from')->call($verb, $uri);

            if (! $this->answers($expected, $response)) {
                $wrong[] = sprintf('%s (%s): expected %s, got %d%s', $key, $rule, $expected, $response->getStatusCode(), $response->isRedirect() ? ' to '.$response->headers->get('Location') : '');
            }
        }

        $this->assertSame([], $wrong, count($wrong).' of '.count($routes).' routes answer '.$role.' otherwise than the matrix says.');
    }

    /** @return array<string, ?User> each role of the matrix, as one of the fixture's people (none for signed_out) */
    private function household(): array
    {
        $users = [];
        $owner = null;
        foreach (PermissionsMatrix::people()['people'] as $p) {
            $user = User::query()->create(['name' => $p['name'], 'email' => $p['sign_in'], 'password' => Hash::make('a long test password')]);
            $owner ??= $user;
            if ($p['role'] !== 'owner' && Schema::hasTable('household_people')) {
                DB::table('household_people')->insert([
                    'user_id' => $user->id,
                    'role' => $p['role'],
                    'active' => $p['active'],
                    'code_expires_at' => null,
                    'must_choose_password' => false,
                    'added_by' => $owner->id,
                    'removed_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $role = $p['role'] === 'viewer' && ! $p['active'] ? 'turned_off' : $p['role'];
            $users[$role] = $user;
        }
        $this->assertSame(['owner', 'member', 'viewer', 'turned_off'], array_keys($users));
        $this->assertSame((int) $owner->id, (int) User::query()->min('id'), 'The owner is the first account.');

        return $users + ['signed_out' => null];
    }

    /** The route's address, each part in braces filled with something that names no row. */
    private function uriFor(string $uri): string
    {
        $uri = preg_replace_callback('/\{(\w+)\??\}/', static fn (array $m): string => match ($m[1]) {
            'fallbackPlaceholder' => 'no-such-page-for-the-matrix',
            'path' => 'no-such-file-for-the-matrix.txt',
            'file' => 'no-such-icon-for-the-matrix.png',
            // As the routes' own patterns ask: 32 hexadecimal digits, and lower-case letters.
            'token' => str_repeat('f', 32),
            'kind' => 'no_such_kind',
            default => '999999',
        }, $uri);

        return '/'.ltrim((string) $uri, '/');
    }

    private function answers(string $expected, TestResponse $response): bool
    {
        $status = $response->getStatusCode();
        $location = $response->isRedirect() ? (string) $response->headers->get('Location') : null;

        return match ($expected) {
            'refused' => $status === 403,
            'not-found' => $status === 404,
            'sign-in' => $location === route('login'),
            'home' => $location === route('home') || $location === url('/'),
            'sign-in-form' => $status === 200 || $location === url('/matrix-came-from'),
            'open' => ! in_array($status, [401, 403, 405, 419], true) && $status < 500 && $location !== route('login'),
        };
    }
}
