<?php

declare(strict_types=1);

namespace App\Core\Time;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use DateInterval;
use Illuminate\Support\Facades\Date;

/**
 * A clock tests can set and move. install() binds it in the container and freezes Laravel's Date too,
 * so Eloquent timestamps follow the same time. Database defaults (now() in SQL) do NOT follow it:
 * the app always passes its own times.
 */
final class TestClock implements Clock
{
    private CarbonImmutable $now;

    public function __construct(CarbonImmutable|string $at = '2027-01-15 06:00:00')
    {
        $this->now = self::utc($at);
        Date::setTestNow($this->now);
    }

    public static function install(CarbonImmutable|string $at = '2027-01-15 06:00:00'): self
    {
        $clock = new self($at);
        app()->instance(Clock::class, $clock);

        return $clock;
    }

    public function now(): CarbonImmutable
    {
        return $this->now;
    }

    public function set(CarbonImmutable|string $at): self
    {
        $this->now = self::utc($at);
        Date::setTestNow($this->now);

        return $this;
    }

    public function advance(DateInterval|string $by): self
    {
        // A string is read by CarbonInterval, for example '30 minutes' or '2 days 3 hours'.
        return $this->set($this->now->add(is_string($by) ? CarbonInterval::fromString($by) : $by));
    }

    private static function utc(CarbonImmutable|string $at): CarbonImmutable
    {
        return is_string($at) ? CarbonImmutable::parse($at, 'UTC')->utc() : $at->utc();
    }
}
