<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;

/**
 * Another doctor goes on with an alert that somebody took and did not finish (plan-WP-18 decision 33). Who took it first stays on it, and
 * the time for an outcome does not start again.
 */
final class TakeOverAlert
{
    public function __construct(
        private readonly AlertDesk $desk,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string  $seenDoctorId  who had it on the page, so that two doctors never call the same patient */
    public function handle(User $user, string $alertId, string $seenDoctorId): CriticalAlert
    {
        return DB::transaction(function () use ($user, $alertId, $seenDoctorId): CriticalAlert {
            $seat = $this->desk->seatOrFail($user);
            $alert = $this->desk->find($user, $alertId);
            if (! AlertOutcome::isOpen($alert)) {
                throw new VaultProblem('alert_finished', 409);
            }
            if ($alert->assigned_doctor_id !== $seenDoctorId || $seenDoctorId === $seat->doctorId) {
                throw new VaultProblem('already_taken_over', 409);
            }
            if (! $this->desk->mayBeTakenOver($alert)) {
                throw new VaultProblem('cannot_take_over', 409);
            }
            if (DB::update("UPDATE critical_alerts SET assigned_doctor_id = ?, updated_at = ? WHERE id = ? AND assigned_doctor_id = ? AND (outcome IS NULL OR outcome = 'not_reached')",
                [$seat->doctorId, $this->clock->now()->format('Y-m-d H:i:s.uP'), $alert->id, $seenDoctorId]) === 0) {
                throw new VaultProblem('already_taken_over', 409);
            }
            $this->audit->audit('vault.alert.taken_over', $alert->refresh(), ['assigned_doctor_id' => $seenDoctorId], ['assigned_doctor_id' => $seat->doctorId]);

            return $alert;
        }, 3);
    }
}
