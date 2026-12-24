<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One file of a login is taken in at a time, a page or an original PDF (plan-WP-18 decisions 7 and 13 b). The second one is
 * not kept waiting: the browser sends its pages one after the other, so a parallel one is a mistake or a flood.
 */
final class OneUploadAtATime
{
    /** Longer than one file takes: the lock of a worker that died is free again after this. */
    private const int HELD_AT_MOST_SECONDS = 60;

    /**
     * @template T
     *
     * @param  Closure(): T  $upload
     * @return T
     *
     * @throws UploadRefused `one_upload_at_a_time`
     * @throws Throwable what the upload itself throws
     */
    public function run(string $userId, Closure $upload): mixed
    {
        $lock = Cache::lock('vault:upload:'.$userId, self::HELD_AT_MOST_SECONDS);
        if (! $lock->get()) {
            throw UploadRefused::because('one_upload_at_a_time', retryAfter: 1);
        }

        try {
            return $upload();
        } finally {
            $lock->release();
        }
    }
}
