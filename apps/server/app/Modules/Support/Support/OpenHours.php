<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;

/** The hours in which our people read messages and call back (`support.open_hours`, a Dhaka clock; plan-WP-15 decisions 22, 23 and 34). */
final class OpenHours
{
    /** A call can be asked for today and on the next two days. */
    private const int CALL_DAYS = 3;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** @return array{from: string, to: string} HH:MM, for the sentence above every field */
    public function hours(): array
    {
        $hours = $this->settings->json('support.open_hours');

        return ['from' => (string) $hours['from'], 'to' => (string) $hours['to']];
    }

    /** @param  CarbonImmutable|null  $now  the reading that the caller decides with; two readings of the clock are never equal */
    public function isOpen(?CarbonImmutable $now = null): bool
    {
        $now ??= $this->clock->now();
        [$from, $to] = $this->on($now, 0);

        return $now->gte($from) && $now->lt($to);
    }

    /** Now while we are open, else when we open next. */
    public function nextStart(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= $this->clock->now();
        [$from, $to] = $this->on($now, 0);

        return match (true) {
            $now->lt($from) => $from,
            $now->lt($to) => $now,
            default => $this->on($now, 1)[0],
        };
    }

    /** @return list<array{from: CarbonImmutable, to: CarbonImmutable}> when we can call: what is left of today, tomorrow, the day after */
    public function callTimes(): array
    {
        $now = $this->clock->now();
        $times = [];
        for ($day = 0; $day < self::CALL_DAYS; $day++) {
            [$from, $to] = $this->on($now, $day);
            if ($now->lt($to)) {
                $times[] = ['from' => $from->max($now), 'to' => $to];
            }
        }

        return $times;
    }

    public function mayCallAt(CarbonImmutable $time): bool
    {
        return array_any($this->callTimes(), fn (array $free): bool => $time->gte($free['from']) && $time->lt($free['to']));
    }

    /** @return array{CarbonImmutable, CarbonImmutable} the opening and the end, so many days from the day of this moment in Dhaka */
    private function on(CarbonImmutable $now, int $days): array
    {
        $day = DhakaTime::toDhaka($now)->addDays($days);
        $hours = $this->hours();

        return [$day->setTimeFromTimeString($hours['from'])->utc(), $day->setTimeFromTimeString($hours['to'])->utc()];
    }
}
