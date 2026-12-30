<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/** When the runner of "a doctor now" last looked at the line. Kept beside the queue it runs on: without that nothing runs either. */
final class QueuePulse
{
    private const string KEY = 'booking:instant_queue:last_run';

    private const int KEPT_SECONDS = 86400;

    public function __construct(private readonly Clock $clock) {}

    public function beat(): void
    {
        Cache::put(self::KEY, $this->clock->now()->getTimestamp(), self::KEPT_SECONDS);
    }

    public function last(): ?CarbonImmutable
    {
        $at = Cache::get(self::KEY);

        return is_int($at) ? CarbonImmutable::createFromTimestampUTC($at) : null;
    }
}
