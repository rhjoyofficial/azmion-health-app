<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The permission set of a user (plan-WP-07 decision 34, R21, spec/03 principle 3): the union of the permission keys
 * of the user's ACTIVE roles (revoked_at IS NULL), with the role codes, loaded in ONE query and cached.
 *
 * Cache: one entry per user under a version key. Any change to roles, grants or role assignments must call
 * flush(), which moves the version so every cached set is out of date at once; the Role, Permission and UserRole
 * models do it on save and delete (FoundationServiceProvider), PermissionCatalogueSeeder at its end, and every other
 * writer (GrantRole, RevokeRole, the role editor of WP-09) after its commit. Entries also expire after
 * CACHE_SECONDS, so a writer that forgets is wrong for minutes, never for ever. Only lists of strings are cached:
 * they survive a serializing store (CLAUDE.md trap).
 *
 * Bound scoped: within one request the set is read from memory while the version has not moved.
 */
final class PermissionSet implements PermissionLookup
{
    public const string VERSION_KEY = 'permissions:version';

    /** A safety bound, not a business value: the version bump is what makes a change visible at once. */
    private const int CACHE_SECONDS = 600;

    /** @var array<string, array{version: string, roles: list<string>, permissions: list<string>}> user id => set */
    private array $memo = [];

    /** @var array<string, true>|null catalogue key => true, read once per process from the matrix file */
    private static ?array $catalogue = null;

    public function __construct(private readonly Cache $cache) {}

    /** @return list<string> sorted permission keys of the user's active roles */
    public function permissionsFor(User $user): array
    {
        return $this->load($user)['permissions'];
    }

    /** @return list<string> sorted codes of the user's active roles */
    public function rolesFor(User $user): array
    {
        return $this->load($user)['roles'];
    }

    /** Make every cached set out of date (call after any change to roles, grants or role assignments). */
    public function flush(): void
    {
        $this->cache->forever(self::VERSION_KEY, Str::random(20));
        $this->memo = [];
    }

    /**
     * Is $ability a key of the permission catalogue? Read from database/data/permission-matrix.php, so the Gate can
     * leave every other ability (policy names, later WPs) to its own definition without touching a table (R21).
     */
    public static function isCatalogueKey(string $ability): bool
    {
        if (self::$catalogue === null) {
            /** @var list<array{key: string}> $rows */
            $rows = require database_path('data/permission-matrix.php');
            self::$catalogue = array_fill_keys(array_column($rows, 'key'), true);
        }

        return isset(self::$catalogue[$ability]);
    }

    /** @return array{version: string, roles: list<string>, permissions: list<string>} */
    private function load(User $user): array
    {
        $version = $this->version();
        $memo = $this->memo[$user->id] ?? null;
        if ($memo !== null && $memo['version'] === $version) {
            return $memo;
        }

        $key = "permissions:{$version}:user:{$user->id}";
        $cached = $this->cache->get($key);
        if (! self::isSet($cached)) {
            $cached = $this->query($user);
            $this->cache->put($key, $cached, self::CACHE_SECONDS);
        }

        return $this->memo[$user->id] = ['version' => $version, ...$cached];
    }

    private function version(): string
    {
        $version = $this->cache->get(self::VERSION_KEY);
        if (is_string($version) && $version !== '') {
            return $version;
        }

        $this->flush();

        return (string) $this->cache->get(self::VERSION_KEY);
    }

    /** @return array{roles: list<string>, permissions: list<string>} one query: the active roles and their keys */
    private function query(User $user): array
    {
        $rows = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $user->id)
            ->whereNull('user_roles.revoked_at')
            ->get(['roles.code', 'permissions.key']);

        $roles = $rows->pluck('code')->filter(fn (mixed $c): bool => is_string($c))->unique()->sort()->values()->all();
        $permissions = $rows->pluck('key')->filter(fn (mixed $k): bool => is_string($k))->unique()->sort()->values()->all();

        return ['roles' => array_values($roles), 'permissions' => array_values($permissions)];
    }

    /** @phpstan-assert-if-true array{roles: list<string>, permissions: list<string>} $value */
    private static function isSet(mixed $value): bool
    {
        return is_array($value)
            && isset($value['roles'], $value['permissions'])
            && is_array($value['roles']) && is_array($value['permissions']);
    }
}
