<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\VersionedCache;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * The active specialities as every reader of the public list gets them (plan-WP-11 decision 25), behind one VersionedCache
 * group. Every write of a department or a speciality calls changing() in its transaction, so the first read after the commit
 * sees it. One instance: writers and readers of one process share the count of uncommitted changes. How many doctors
 * a speciality has is not kept here: it changes with every doctor.
 */
#[Singleton]
final class CatalogueCache
{
    private const string GROUP = 'specialities';

    /** Part of the item key: changed whenever the kept shape changes. */
    private const string ITEM = 'v1:active';

    private readonly VersionedCache $cache;

    public function __construct(CacheFactory $cache)
    {
        $seconds = config('core.settings.cache_seconds', 300);
        $this->cache = new VersionedCache($cache, 'doctors', is_int($seconds) ? $seconds : 300);
    }

    /**
     * @param  Closure(): list<array<string, mixed>>  $load  plain arrays only: the store serializes
     * @return list<array<string, mixed>>
     */
    public function active(Closure $load): array
    {
        return $this->cache->remember(self::GROUP, self::ITEM, $load);
    }

    public function changing(): void
    {
        $this->cache->changing(self::GROUP);
    }
}
