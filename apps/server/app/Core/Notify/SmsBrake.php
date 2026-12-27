<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Contracts\Cache\Repository;

/**
 * How many SMS leave in one second (plan-WP-15 decision 2, `sms.per_second`, 0 = no brake): one count for all workers. Every
 * message is counted, and only the ordinary ones wait: they give way to a code or a ring of the same second.
 */
final class SmsBrake
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly Repository $cache,
        private readonly Clock $clock,
    ) {}

    /** Counts one message. 0: it may leave now; else so many seconds later, one after the other and not all in the next second. */
    public function secondsToWait(Pot $pot): int
    {
        $limit = $this->settings->int('sms.per_second');
        if ($limit < 1) {
            return 0;
        }
        // Without the cache there is no count; a message, and above all a code, is worth more than the speed.
        $over = rescue(function () use ($limit): int {
            $key = 'sms.second.'.$this->clock->now()->getTimestamp();
            $this->cache->add($key, 0, 10);

            return (int) $this->cache->increment($key) - $limit;
        }, 0);

        return $pot === Pot::Normal && $over > 0 ? intdiv($over - 1, $limit) + 1 : 0;
    }
}
