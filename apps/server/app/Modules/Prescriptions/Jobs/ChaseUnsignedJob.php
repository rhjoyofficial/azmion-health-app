<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Core\Time\Clock;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Reads\UnsignedPrescriptions;
use App\Modules\Prescriptions\Support\ConsultNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every five minutes: a doctor who has neither signed nor ended a consult is reminded, once for each (plan-WP-17 decision 25). Whoever
 * waits longer than a day has been reminded long ago and stands on the list of the office.
 */
final class ChaseUnsignedJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function handle(UnsignedPrescriptions $unsigned, ConsultStates $consults, ConsultNotices $notices, Clock $clock): void
    {
        foreach ($unsigned->toRemind()->where('ended_at', '>', $clock->now()->subDay())->reorder()->lazyById(200) as $row) {
            try {
                $notices->notSigned($consults->get((string) $row->id));
            } catch (Throwable $fault) {
                // One consult that fails keeps no other doctor from being reminded.
                report($fault);
            }
        }
    }
}
