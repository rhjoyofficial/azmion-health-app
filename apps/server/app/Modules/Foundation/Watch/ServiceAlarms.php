<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Models\ServiceCheck;
use Carbon\CarbonImmutable;

/**
 * The book of the watch: one line for each service and look, and one alarm from the first red to the last. Two reds in a row open an
 * alarm, two greens in a row end it. It is told at once, again after `monitoring.repeat_minutes` until an admin has seen it, and once when
 * it is over. A service that comes and goes is not told more often than that either: the page shows each time.
 */
final readonly class ServiceAlarms
{
    /** Two looks are "in a row" when no more than this lies between them: a release or a stopped watch begins the count anew. */
    private const int IN_A_ROW_MINUTES = 3;

    private const int A_DAY = 1440;

    public function __construct(private SettingsService $settings, private AlarmCall $call, private Clock $clock) {}

    public function look(string $service, Probe $answer): void
    {
        $now = $this->clock->now();
        $before = ServiceCheck::query()->where('service', $service)->where('checked_at', '>=', $now->subMinutes(self::IN_A_ROW_MINUTES))->orderByDesc('checked_at')->first();
        $isWell = $answer->fault === null;
        ServiceCheck::query()->create(['service' => $service, 'checked_at' => $now, 'ok' => $isWell, 'latency_ms' => $answer->milliseconds, 'detail' => $answer->fault]);

        $alarm = ServiceAlarm::query()->where('service', $service)->whereNull('ended_at')->first();
        $isSecond = $before !== null && $before->ok === $isWell;
        if (! $isWell) {
            if ($alarm === null && $isSecond) {
                $alarm = ServiceAlarm::query()->create(['service' => $service, 'started_at' => $before->checked_at, 'detail' => $answer->fault]);
            }
            if ($alarm !== null && $alarm->seen_at === null && $this->isTurn($service, $now)) {
                $this->tell($alarm, AlarmNews::Red);
            }

            return;
        }
        if ($alarm !== null && $isSecond) {
            $this->end($alarm, $before->checked_at);
        }
    }

    /** Also of an alarm that was told without the database (WithoutDatabase). */
    public function end(ServiceAlarm $alarm, CarbonImmutable $at): void
    {
        if ($alarm->told_at !== null) {
            $this->tell($alarm, AlarmNews::Well);
        }
        $alarm->forceFill(['ended_at' => $at])->save();
    }

    /** First told, then written down: a watch that dies between the two tells it twice, never not at all. */
    private function tell(ServiceAlarm $alarm, AlarmNews $news): void
    {
        $now = $this->clock->now();
        if ($this->call->tell($alarm, $news) && $news === AlarmNews::Red) {
            $alarm->forceFill(['told_at' => $now])->save();
        }
    }

    private function isTurn(string $service, CarbonImmutable $now): bool
    {
        $minutes = in_array($service, config()->array('health.watch.once_a_day'), true) ? self::A_DAY : $this->settings->int('monitoring.repeat_minutes');

        return ! ServiceAlarm::query()->where('service', $service)->where('told_at', '>', $now->subMinutes($minutes))->exists();
    }
}
