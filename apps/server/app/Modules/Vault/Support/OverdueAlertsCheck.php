<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Health\HealthCheck;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Red when the escalation stands still, or when an alert has been open for a day, escalated or not: nobody must be able to forget one in
 * silence (plan-WP-18 decision 35).
 */
final class OverdueAlertsCheck implements HealthCheck
{
    private const int GRACE_MINUTES = 2;

    private const int OPEN_HOURS = 24;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function name(): string
    {
        return 'critical_alerts';
    }

    public function run(): void
    {
        $now = $this->clock->now();
        $silent = fn (): Builder => CriticalAlert::query()->whereNull('escalated_at');
        $late = fn (string $key) => $now->subMinutes($this->settings->int($key) + self::GRACE_MINUTES);
        if ($silent()->whereNull('acknowledged_at')->where('raised_at', '<', $late('alerts.critical_ack_minutes'))->exists()) {
            throw new RuntimeException('a critical value alert waits for a doctor and was not escalated in time');
        }
        if ($silent()->whereNotNull('acknowledged_at')->whereNull('outcome')->where('acknowledged_at', '<', $late('alerts.critical_outcome_minutes'))->exists()) {
            throw new RuntimeException('a critical value alert has no outcome and was not escalated in time');
        }
        if (AlertOutcome::open(CriticalAlert::query())->where('raised_at', '<', $now->subHours(self::OPEN_HOURS))->exists()) {
            throw new RuntimeException('a critical value alert has been open for more than '.self::OPEN_HOURS.' hours');
        }
    }
}
