<?php

namespace Tests\Support;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * The permissions matrix of Keep 0.7 (HouseholdPeople/permissions.php) and the
 * routes it is about, as the running application's router lists them: Keep's,
 * the shared platform's, the UI package's and Laravel's own.
 */
final class PermissionsMatrix
{
    /** @return array{roles: list<string>, outcomes: array<string, string>, rules: array<string, array<string, string>>, stub: list<string>, routes: array<string, string>} */
    public static function matrix(): array
    {
        return require base_path('tests/Support/HouseholdPeople/permissions.php');
    }

    /** @return array<string, mixed> people.json */
    public static function people(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPeople/people.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** "GET /accounts/{account}": GET stands for GET and HEAD; ANY for a route that answers every method. */
    public static function key(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        $method = count($methods) === 1 ? $methods[0] : 'ANY';

        return $method.' /'.ltrim($route->uri(), '/');
    }

    /** @return array<string, Route> every route, by its key */
    public static function routes(): array
    {
        $routes = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            $routes[self::key($route)] = $route;
        }
        ksort($routes);

        return $routes;
    }

    /** Where a route comes from: keep, platform, ui or laravel. */
    public static function source(Route $route): string
    {
        $action = $route->getActionName();

        return match (true) {
            str_starts_with($action, 'App\\') => 'keep',
            str_starts_with($action, 'Anvil\\Platform\\') => 'platform',
            str_starts_with($action, 'Anvil\\Ui\\') => 'ui',
            default => 'laravel',
        };
    }
}
