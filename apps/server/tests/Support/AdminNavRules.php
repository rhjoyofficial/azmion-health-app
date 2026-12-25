<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Foundation\Support\OwnLogin;
use Illuminate\Routing\Route as RoutingRoute;

/**
 * The rules of the admin menu test that are not the tree itself (plan-WP-09 decision 46): how a route guards a page,
 * whether an item asks what its route asks, and what may stand in admin-nav.ts after the list. A class of its own,
 * so the rules can be changed and proved without editing tests/Feature/Admin/AdminNavTest.php.
 */
final class AdminNavRules
{
    /**
     * How the route guards its page. Two forms are read: `can:<key>` (every one of them must be held; `can:` takes
     * the ability first, so only that part is read) and `can_any:<k1>,<k2>,...` (one of them is enough; the route
     * middleware App\Core\Http\Middleware\CanAny). `form` says which form was read: `can`, `can_any`, `mixed` when
     * the route carries both, or null when it carries neither (a page guarded another way is taught here first).
     * An ability of OwnLogin is read as its key: beside the holders of the key it lets in only a doctor who applies, and no
     * doctor login gets into the admin panel.
     *
     * @return array{form: string|null, keys: list<string>}
     */
    public static function routeGuard(RoutingRoute $route): array
    {
        $keys = [];
        $forms = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if (str_starts_with($middleware, 'can:')) {
                $forms['can'] = true;
                $ability = explode(',', substr($middleware, 4))[0];
                $keys[] = OwnLogin::KEYS[$ability] ?? $ability;
            } elseif (str_starts_with($middleware, 'can_any:')) {
                $forms['can_any'] = true;
                array_push($keys, ...explode(',', substr($middleware, 8)));
            }
        }

        $form = match (count($forms)) {
            0 => null,
            1 => (string) array_key_first($forms),
            default => 'mixed',
        };

        return ['form' => $form, 'keys' => $keys];
    }

    /**
     * Null when an item with the keys $itemKeys asks exactly what the route guard asks, else why not. A person who
     * holds only one of the item's keys sees the item, so the page must let that person in, and no more people.
     *
     * @param  list<string>  $itemKeys
     * @param  array{form: string|null, keys: list<string>}  $guard
     */
    public static function guardProblem(array $itemKeys, array $guard): ?string
    {
        $asked = ($guard['form'] ?? 'nothing').': '.implode(', ', $guard['keys']);

        if ($guard['form'] === null || $guard['keys'] === []) {
            return 'the route names no permission this test can read (see AdminNavRules::routeGuard)';
        }
        if ($guard['form'] === 'mixed') {
            return "the route carries both can: and can_any: ({$asked}); a menu page has one guard";
        }
        if (count(array_unique($itemKeys)) !== count($itemKeys)) {
            return 'the item names a key twice: '.implode(', ', $itemKeys);
        }

        if (count($itemKeys) === 1) {
            if ($guard['form'] !== 'can') {
                return "an item with one key needs a route with can:{$itemKeys[0]}, the route asks {$asked}";
            }
            if ($guard['keys'] !== $itemKeys) {
                return "the item shows with {$itemKeys[0]}, the route asks for ".implode(' and ', $guard['keys']);
            }

            return null;
        }

        if ($guard['form'] !== 'can_any') {
            return 'an item with the keys '.implode(', ', $itemKeys)." (any one shows it) needs a route with can_any: of exactly those keys, the route asks {$asked}";
        }
        $item = $itemKeys;
        $route = $guard['keys'];
        sort($item);
        sort($route);
        if ($item !== $route) {
            return 'the item shows with any of '.implode(', ', $itemKeys).", the route lets in {$asked}";
        }

        return null;
    }

    /**
     * What stands in admin-nav.ts besides the one list that this test can read (finding E-1 of the shared base's
     * independent check): code after the list is invisible to the reading of the list, so (1) only white space and
     * line comments may follow the closing `];`, and (2) the name `adminNav` appears once, in its `export const` line.
     *
     * @return list<string>
     */
    public static function trailProblems(string $source): array
    {
        if (preg_match('/^export const adminNav: NavNode\[\] = \[.*?^\];$/ms', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return ['admin-nav.ts must hold `export const adminNav: NavNode[] = [ ... ];` with the closing `];` at the start of a line'];
        }

        $problems = [];
        $after = substr($source, $match[0][1] + strlen($match[0][0]));
        if (preg_match('#\A(?:\s+|//[^\n]*)*\z#', $after) !== 1) {
            $problems[] = 'admin-nav.ts has more than white space and line comments after the closing `];` of the list: the list is the last statement of the file';
        }

        $uses = preg_match_all('/\badminNav\b/', $source);
        if ($uses !== 1) {
            $problems[] = "admin-nav.ts names adminNav {$uses} times: only its `export const adminNav` line may name it, nothing in the file changes the list after it is written";
        }

        return $problems;
    }
}
