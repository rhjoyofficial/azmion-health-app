<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;

/** A doctor takes an alert (plan-WP-18 decision 33): one conditional UPDATE, one winner. No second step: seconds count, and it widens nothing. */
final class AcknowledgeAlert
{
    public function __construct(
        private readonly AlertDesk $desk,
        private readonly PersonsNear $near,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $user, string $alertId): CriticalAlert
    {
        return DB::transaction(function () use ($user, $alertId): CriticalAlert {
            $seat = $this->desk->seatOrFail($user);
            $alert = $this->desk->find($user, $alertId);
            $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
            if (DB::update('UPDATE critical_alerts SET acknowledged_at = ?, acknowledged_by = ?, assigned_doctor_id = ?, updated_at = ? WHERE id = ? AND acknowledged_at IS NULL',
                [$now, $seat->doctorId, $seat->doctorId, $now, $alert->id]) === 0) {
                throw new VaultProblem('already_acknowledged', 409);
            }
            $this->audit->audit('vault.alert.acknowledged', $alert->refresh(), after: ['assigned_doctor_id' => $seat->doctorId,
                'is_own_side' => in_array(Observation::query()->whereKey($alert->observation_id)->value('person_id'), $this->near->of($user), true)]);

            return $alert;
        }, 3);
    }
}
