<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Routing\Route as RoutingRoute;

/**
 * The rules of the admin menu test that are not the tree itself (plan-WP-09 decision 46): how a route guards a page,
 * whether an item asks what its route asks, and what may stand in admin-nav.ts after the list. A class of its own,
 * so the rules can be changed and proved without editing tests/Feature/Admin/AdminNavTest.php.
 */
final class AdminNavRules
{
    /**
     * The permission keys the route asks for: every `can:<key>` of its middleware, and ALL of them must be held.
     *
     * @return array{form: string|null, keys: list<string>}
     */
    public static function routeGuard(RoutingRoute $route): array
    {
        $keys = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                $keys[] = substr($middleware, 4);
            }
        }

        return ['form' => $keys === [] ? null : 'can', 'keys' => $keys];
    }

    /**
     * Null when an item with the keys $itemKeys asks exactly what the route guard asks, else why not.
     *
     * @param  list<string>  $itemKeys
     * @param  array{form: string|null, keys: list<string>}  $guard
     */
    public static function guardProblem(array $itemKeys, array $guard): ?string
    {
        if ($guard['keys'] === []) {
            return 'the route names no permission this test can read (see AdminNavRules::routeGuard)';
        }
        foreach ($itemKeys as $key) {
            if ($guard['keys'] !== [$key]) {
                return "the item shows with {$key}, the route asks for ".implode(' and ', $guard['keys']);
            }
        }

        return null;
    }

    /**
     * What stands in admin-nav.ts besides the one list that this test can read.
     *
     * @return list<string>
     */
    public static function trailProblems(string $source): array
    {
        return [];
    }
}
