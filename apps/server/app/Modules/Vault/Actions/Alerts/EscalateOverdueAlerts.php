<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertRow;
use App\Modules\Vault\Support\EscalationReason;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\SmsOfThisRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every minute (plan-WP-18 decision 35): the alerts nobody took in time, and those a doctor took and never finished. It reads the table and
 * needs no queue. Each alert is read again behind its locks in a transaction of its own, so two runs at once are safe, and one that
 * fails never stops the others.
 */
final class EscalateOverdueAlerts
{
    private const int BATCH = 200;

    public function __construct(
        private readonly EscalateAlert $escalate,
        private readonly PersonRow $people,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return int how many were escalated */
    public function handle(): int
    {
        $run = new SmsOfThisRun;
        $now = $this->clock->now();

        return $this->all(EscalationReason::NotAcknowledged, $now->subMinutes($this->settings->int('alerts.critical_ack_minutes')), $run)
            + $this->all(EscalationReason::NoOutcome, $now->subMinutes($this->settings->int('alerts.critical_outcome_minutes')), $run);
    }

    private function all(EscalationReason $reason, CarbonImmutable $before, SmsOfThisRun $run): int
    {
        [$done, $failed] = [0, []];
        do {
            $due = self::due($reason, $before)->join('observations', 'observations.id', '=', 'critical_alerts.observation_id')->whereNotIn('critical_alerts.id', $failed)
                ->orderBy('observations.person_id')->orderBy('critical_alerts.raised_at')->orderBy('critical_alerts.id')->limit(self::BATCH)
                ->toBase()->get(['critical_alerts.id', 'observations.person_id']);
            foreach ($due as $row) {
                try {
                    $done += $this->one($row->id, $row->person_id, $reason, $before, $run) ? 1 : 0;
                } catch (Throwable $fault) {
                    report($fault);
                    $failed[] = $row->id;
                }
            }
        } while ($due->count() === self::BATCH);

        return $done;
    }

    private function one(string $alertId, string $personId, EscalationReason $reason, CarbonImmutable $before, SmsOfThisRun $run): bool
    {
        $texted = DB::transaction(function () use ($alertId, $personId, $reason, $before, $run): ?array {
            $this->people->lock($personId);
            $alert = AlertRow::lock($alertId);
            if ($alert === null || ! self::due($reason, $before)->whereKey($alertId)->exists()) {
                return null;
            }

            return $this->escalate->handle($alert, $alert->observation()->firstOrFail(), $reason, $run);
        }, 3);
        $run->add($texted ?? [], $personId);

        return $texted !== null;
    }

    /** @return Builder<CriticalAlert> */
    private static function due(EscalationReason $reason, CarbonImmutable $before): Builder
    {
        $waiting = CriticalAlert::query()->whereNull('critical_alerts.escalated_at');

        return $reason === EscalationReason::NotAcknowledged
            ? $waiting->whereNull('critical_alerts.acknowledged_at')->where('critical_alerts.raised_at', '<=', $before)
            : $waiting->whereNotNull('critical_alerts.acknowledged_at')->whereNull('critical_alerts.outcome')->where('critical_alerts.acknowledged_at', '<=', $before);
    }
}
