<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Only so many pictures are redrawn at once (plan-WP-18 decision 13 a): each one holds a PHP worker and its memory. How
 * many is a fact of the server (`core.files.reencode_parallel`), not a business value. The places are counted in Valkey, so
 * all servers together never pass the number.
 */
final class RedrawFunnel
{
    private const string NAME = 'vault:redraw:';

    /** Longer than any redraw takes: a place whose worker died is free again after this. */
    private const int HELD_AT_MOST_SECONDS = 30;

    /**
     * @template T
     *
     * @param  Closure(): T  $redraw
     * @return T
     *
     * @throws UploadRefused `busy_try_again` when no place got free in time
     * @throws Throwable what the redraw itself throws
     */
    public function run(Closure $redraw): mixed
    {
        return Cache::funnel(self::NAME)
            ->limit(config()->integer('core.files.reencode_parallel'))
            ->releaseAfter(self::HELD_AT_MOST_SECONDS)
            ->block(UploadLimits::FUNNEL_WAIT_SECONDS)
            ->then($redraw, fn () => throw UploadRefused::because('busy_try_again', retryAfter: UploadLimits::FUNNEL_WAIT_SECONDS));
    }
}
