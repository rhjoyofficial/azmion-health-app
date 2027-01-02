<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;

/**
 * A clock that runs on between two readings, as the real one does. TestClock stands still, so it cannot show a decision that reads the
 * time twice and compares the two (finding 2 of the walks of 2 January 2027: support was closed at every hour).
 */
final class RunningClock implements Clock
{
    public int $readings = 0;

    private function __construct(private CarbonImmutable $now, private readonly int $microseconds) {}

    public static function install(string $at, int $microseconds = 1): self
    {
        $clock = new self(CarbonImmutable::parse($at, 'UTC'), $microseconds);
        app()->instance(Clock::class, $clock);

        return $clock;
    }

    public function now(): CarbonImmutable
    {
        $this->readings++;

        return $this->now = $this->now->addMicroseconds($this->microseconds);
    }
}
