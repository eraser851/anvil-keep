<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * The permissions matrix itself (HouseholdPeople/permissions.php; Keep 0.7
 * plan, section B and order step 2), checked against the router on every run:
 * every route has a row and every row a route, every rule and outcome is
 * known, and no row breaks what the route's own definition shows. A route
 * added later fails here until it is placed. Walking the matrix is
 * PermissionsMatrixTest.
 */
class PermissionsMatrixFileTest extends TestCase
{
    public function test_every_route_has_a_row_and_every_row_a_route(): void
    {
        $matrix = PermissionsMatrix::matrix();
        $routes = PermissionsMatrix::routes();

        $this->assertSame(count(Route::getRoutes()->getRoutes()), count($routes), 'Two routes share a key.');
        $this->assertSame([], array_values(array_diff(array_keys($routes), array_keys($matrix['routes']))), 'Routes with no row in the permissions matrix: place each in HouseholdPeople/permissions.php.');
        $this->assertSame([], array_values(array_diff(array_keys($matrix['routes']), array_keys($routes))), 'Rows of the permissions matrix for routes that no longer exist.');
        $this->assertSame([], array_values(array_diff($matrix['stub'], array_keys($matrix['routes']))), 'Stubbed routes that are not rows.');
    }

    public function test_every_row_names_a_known_rule_and_every_rule_known_outcomes(): void
    {
        $matrix = PermissionsMatrix::matrix();

        $this->assertSame(['owner', 'member', 'viewer', 'turned_off', 'signed_out'], $matrix['roles']);
        $this->assertSame([], array_values(array_unique(array_diff($matrix['routes'], array_keys($matrix['rules'])))), 'Rows naming an unknown rule.');
        foreach ($matrix['rules'] as $name => $rule) {
            $this->assertSame(array_merge($matrix['roles'], ['plan']), array_keys($rule), "The rule {$name} gives each role, in order, and the plan's words.");
            foreach ($matrix['roles'] as $role) {
                $this->assertArrayHasKey($rule[$role], $matrix['outcomes'], "The rule {$name} gives {$role} an unknown outcome.");
            }
            $this->assertNotSame('', trim($rule['plan']));
        }
        $this->assertSame([], array_values(array_diff(array_keys($matrix['rules']), $matrix['routes'])), 'Rules no row uses.');
    }

    public function test_no_row_breaks_what_its_route_shows(): void
    {
        $matrix = PermissionsMatrix::matrix();
        $problems = [];

        foreach (PermissionsMatrix::routes() as $key => $route) {
            $rule = $matrix['routes'][$key] ?? null;
            if ($rule === null) {
                continue;
            }
            $outcomes = $matrix['rules'][$rule];
            $middleware = $route->gatherMiddleware();
            $gated = array_filter($middleware, static fn (string $m): bool => str_starts_with($m, 'can:')) !== [];
            $source = PermissionsMatrix::source($route);
            $method = explode(' ', $key)[0];

            // The platform's owner-only gates: owner only.
            if ($gated && $rule !== 'owner-platform') {
                $problems[] = "{$key} has a gate but the rule {$rule}";
            }
            // Behind "auth": the signed out and the turned off go to sign in.
            if (in_array('auth', $middleware, true) && ($outcomes['signed_out'] !== 'sign-in' || $outcomes['turned_off'] !== 'sign-in')) {
                $problems[] = "{$key} needs a sign-in but the rule {$rule} lets the signed out or the turned off in";
            }
            // Not behind "auth": nobody is asked to sign in for being signed out (setup sends everyone there).
            if (! in_array('auth', $middleware, true) && ! in_array($rule, ['public', 'setup', 'sign-in-page', 'not-found', 'signed-url'], true)) {
                $problems[] = "{$key} needs no sign-in but the rule {$rule} is for people signed in";
            }
            // Only the sign-in page is "guest".
            if (in_array('guest', $middleware, true) !== ($rule === 'sign-in-page')) {
                $problems[] = "{$key}: guest pages, and only they, are the sign-in page";
            }
            // Setup, and only setup, is under /install.
            if (str_starts_with($route->uri(), 'install') !== ($rule === 'setup')) {
                $problems[] = "{$key}: setup addresses, and only they, have the rule setup";
            }
            // Keep's changes refuse a viewer (section B), but for Taxes › Package's own row, "Yes, without documents",
            // and for the first sign-in, where a viewer chooses a password of their own.
            if ($source === 'keep' && $method !== 'GET' && $rule !== 'setup' && $outcomes['viewer'] !== 'refused' && ! in_array($key, ['POST /taxes/package', 'POST /first-sign-in'], true)) {
                $problems[] = "{$key} changes something but the rule {$rule} lets a viewer";
            }
            // Owner and member: only owner-only rows tell them apart.
            if ($outcomes['owner'] !== $outcomes['member'] && ! in_array($rule, ['owner-keep', 'owner-platform'], true)) {
                $problems[] = "{$key}: the rule {$rule} tells the owner and a member apart";
            }
            // Everyone's own outcome is never wider than the owner's.
            if ($outcomes['owner'] !== 'open' && in_array('open', [$outcomes['member'], $outcomes['viewer']], true)) {
                $problems[] = "{$key}: the rule {$rule} lets someone in where the owner is not";
            }
        }

        $this->assertSame([], $problems);
    }

    public function test_the_rows_by_rule(): void
    {
        $counts = array_count_values(PermissionsMatrix::matrix()['routes']);
        ksort($counts);

        // Written out, so moving a route from one rule to another is a visible change here too.
        $this->assertSame([
            'change' => 182,
            'everyone' => 11,
            'first-sign-in' => 2,
            'not-found' => 1,
            'owner-keep' => 29,
            'owner-platform' => 22,
            'package' => 1,
            'public' => 10,
            'read' => 53,
            'setup' => 17,
            'sign-in-page' => 2,
            'sign-out' => 1,
            'signed-url' => 2,
            'vault' => 8,
        ], $counts);
        $this->assertSame(341, array_sum($counts));
    }
}
