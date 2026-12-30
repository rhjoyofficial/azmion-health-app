<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\CallMessage;
use Carbon\CarbonImmutable;

/** The time of the next line or paper of a consult: now, but never the time of one that stands already. The caller holds the lock on the consult. */
final class NextMoment
{
    public function __construct(private readonly Clock $clock) {}

    public function of(string $consultId): CarbonImmutable
    {
        $now = $this->clock->now();
        $last = CallMessage::query()->where('consult_id', $consultId)->max('sent_at');
        $last = is_string($last) ? CarbonImmutable::parse($last) : null;

        return $last !== null && $last->greaterThanOrEqualTo($now) ? $last->addMicrosecond() : $now;
    }
}
