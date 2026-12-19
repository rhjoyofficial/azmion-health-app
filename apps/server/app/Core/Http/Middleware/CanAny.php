<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware alias `can_any` (plan-WP-09 decision 46): `can_any:<key 1>,<key 2>,...` lets the request through
 * when the signed-in user holds ANY ONE of the keys, asked through the Gate like `can:`; else 403, the same answer
 * as `can:`. A guest, a route that names no key and keys nobody holds are refused (deny by default). It only opens
 * the door to a page that serves several kinds of reader (AD-32 opens for six settings keys): what the page shows
 * each reader is still the Policy's. The admin menu test reads this form (Tests\Support\AdminNavRules): an item
 * with more than one key needs exactly this guard with exactly its keys.
 */
final class CanAny
{
    public function __construct(private readonly Gate $gate) {}

    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        $user = $request->user();
        $keys = array_values(array_filter(array_map('trim', $keys), fn (string $key): bool => $key !== ''));

        if ($user === null || $keys === [] || ! $this->gate->forUser($user)->any($keys)) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
