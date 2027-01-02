<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutySeats;
use RuntimeException;

/** Red when a shift of "a doctor now" runs and nobody has looked at the line for a minute (plan-WP-12 decision 38). */
final class QueueRunnerCheck implements HealthCheck
{
    private const int SILENT_SECONDS = 60;

    public function __construct(private readonly QueuePulse $pulse, private readonly DutySeats $seats, private readonly Clock $clock) {}

    public function name(): string
    {
        return 'instant_queue';
    }

    public function run(): void
    {
        $last = $this->pulse->last();
        if (($last === null || $last->lessThan($this->clock->now()->subSeconds(self::SILENT_SECONDS))) && $this->seats->runningShifts(ShiftKind::InstantGp) !== []) {
            throw new RuntimeException('nobody has looked at the instant line for a minute');
        }
    }
}
