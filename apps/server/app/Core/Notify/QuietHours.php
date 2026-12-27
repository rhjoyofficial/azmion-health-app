<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;

/**
 * The hours of the night in which an ordinary SMS waits (plan-WP-15 decision 11, `notifications.quiet_hours`), on a Dhaka clock.
 * Which texts wait is decided by NoticeRules; the notice in the app is never held.
 */
final class QuietHours
{
    public function __construct(private readonly SettingsService $settings) {}

    /** When the quiet hours end that hold this moment; null: they do not. The first second is quiet, the last one is not. */
    public function endsAt(CarbonImmutable $now): ?CarbonImmutable
    {
        /** @var array{from: string, to: string} $hours */
        $hours = $this->settings->json('notifications.quiet_hours');
        $local = DhakaTime::toDhaka($now);
        $clock = $local->format('H:i');
        $crossesMidnight = $hours['from'] > $hours['to'];
        $isQuiet = $crossesMidnight ? $clock >= $hours['from'] || $clock < $hours['to'] : $clock >= $hours['from'] && $clock < $hours['to'];
        if (! $isQuiet) {
            return null;
        }
        $day = $crossesMidnight && $clock >= $hours['from'] ? $local->addDay() : $local;

        return DhakaTime::fromDhaka($day->format('Y-m-d').' '.$hours['to']);
    }
}
