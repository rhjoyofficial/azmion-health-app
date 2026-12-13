<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * A read cache for data that changes inside database transactions (settings, rule sets), which never serves
 * an uncommitted value and never keeps serving an old one after a commit.
 *
 * Every entry key carries the group's current token. A change calls changing() inside its transaction:
 * - the token is replaced only AFTER the commit, so a reader in another process that cached the old value
 *   during the transaction cached it under the old token, which nobody reads any more;
 * - a rollback replaces nothing (nothing changed);
 * - while this process holds an uncommitted change of the group, its own reads skip the cache entirely,
 *   so the uncommitted value it can see is never stored for others.
 * The token is random, not a counter: if the store evicts it, a new one cannot meet old entries.
 * Only plain arrays and scalars may be stored (the store serializes; objects do not survive, CLAUDE.md trap).
 */
final class VersionedCache
{
    private const int TOKEN_SECONDS = 2_592_000; // 30 days; an expired token only means a cold cache.

    /** @var array<string, int> group => changes of this process not yet committed or rolled back */
    private array $pending = [];

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly string $prefix,
        private readonly int $entrySeconds,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public function remember(string $group, string $item, Closure $load): mixed
    {
        if (($this->pending[$group] ?? 0) > 0) {
            return $load();
        }

        $token = $this->token($group);

        return $this->store()->remember("{$this->prefix}:{$group}:{$token}:{$item}", $this->entrySeconds, $load);
    }

    /** Call inside the transaction that changes the group's data (or outside one: then it takes effect at once). */
    public function changing(string $group): void
    {
        $this->pending[$group] = ($this->pending[$group] ?? 0) + 1;

        DB::afterRollBack(fn () => $this->settle($group));
        DB::afterCommit(function () use ($group): void {
            $this->store()->put($this->tokenKey($group), self::newToken(), self::TOKEN_SECONDS);
            $this->settle($group);
        });
    }

    private function token(string $group): string
    {
        $key = $this->tokenKey($group);
        // add() is atomic (set only if missing), so two first readers cannot overwrite a token a writer just set.
        $this->store()->add($key, self::newToken(), self::TOKEN_SECONDS);
        $token = $this->store()->get($key);

        return is_string($token) ? $token : self::newToken();
    }

    private function settle(string $group): void
    {
        $left = ($this->pending[$group] ?? 0) - 1;
        if ($left > 0) {
            $this->pending[$group] = $left;
        } else {
            unset($this->pending[$group]);
        }
    }

    private function tokenKey(string $group): string
    {
        return "{$this->prefix}:token:{$group}";
    }

    private function store(): Repository
    {
        return $this->cache->store();
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(8));
    }
}
