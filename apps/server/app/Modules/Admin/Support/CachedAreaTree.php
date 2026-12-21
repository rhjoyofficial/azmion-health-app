<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Areas\AreaNode;
use App\Core\Areas\AreaTree;
use App\Core\Areas\PlainAreaTree;
use App\Core\Areas\UpazilaPlace;
use App\Core\Settings\VersionedCache;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Str;

/**
 * The bound AreaTree (plan-WP-09 decision 24): the base's PlainAreaTree behind a VersionedCache group `areas`. Every
 * area write calls changing() inside its transaction, so the token changes after the commit and no reader keeps an
 * old tree (decision 5b; proven by AreasCacheCommittedTest). The store serializes, so only plain arrays go in
 * (AreaNode::toArray() / UpazilaPlace::toArray()), never objects. Bound as a singleton: the writers and the readers of
 * one process share the pending count that keeps an uncommitted change out of the cache.
 */
final class CachedAreaTree implements AreaTree
{
    public const string GROUP = 'areas';

    /** Part of every item key: changed whenever the cached shape changes. */
    private const string FORMAT = 'v1';

    private readonly VersionedCache $cache;

    public function __construct(private readonly PlainAreaTree $plain, CacheFactory $cache)
    {
        $seconds = config('core.settings.cache_seconds', 300);
        $this->cache = new VersionedCache($cache, 'admin:areas', is_int($seconds) ? $seconds : 300);
    }

    public function tree(): array
    {
        /** @var list<array<string, mixed>> $nodes */
        $nodes = $this->cache->remember(self::GROUP, self::FORMAT.':tree', fn (): array => array_map(
            fn (AreaNode $node): array => $node->toArray(),
            $this->plain->tree(),
        ));

        return array_map(fn (array $node): AreaNode => AreaNode::fromArray($node), $nodes);
    }

    public function findUpazila(string $id): ?UpazilaPlace
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        // An unknown id is kept as false (the cache does not keep null), so a miss is not asked again.
        $place = $this->cache->remember(self::GROUP, self::FORMAT.':upazila:'.strtolower($id), fn (): array|false => $this->plain->findUpazila($id)?->toArray() ?? false);

        return is_array($place) ? UpazilaPlace::fromArray($place) : null;
    }

    /** Call inside the transaction of every area write: readers see the change once it commits, never before. */
    public function changing(): void
    {
        $this->cache->changing(self::GROUP);
    }
}
