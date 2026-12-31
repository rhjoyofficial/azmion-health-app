<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Booking\Actions\AfterAlert\EndAlertCall;
use App\Modules\Booking\Support\AlertCall;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\AlertReceivers;
use App\Modules\Vault\Support\AlertRow;
use App\Modules\Vault\Support\EscalationReason;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the doctor did (plan-WP-18 decision 34). "Not reached" is kept and ends nothing: the patient's side is told, and the alert stays open
 * for whoever tries next. What it replaces is kept with its time, its doctor and its note.
 */
final class WriteAlertOutcome
{
    public const int NOTE_MAX = 1000;

    public function __construct(
        private readonly AlertDesk $desk,
        private readonly PersonRow $people,
        private readonly EscalateAlert $escalate,
        private readonly EndAlertCall $endCall,
        private readonly AlertReceivers $receivers,
        private readonly AlertNotices $notices,
        private readonly PersonsNear $near,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $user, string $alertId, AlertOutcome $outcome, ?string $note): CriticalAlert
    {
        $note = trim((string) $note) === '' ? null : trim((string) $note);
        if ($note === null && $outcome->needsNote()) {
            throw new VaultProblem('alert_note_required', field: 'note');
        }

        return DB::transaction(function () use ($user, $alertId, $outcome, $note): CriticalAlert {
            $value = $this->desk->find($user, $alertId)->observation()->firstOrFail();
            $this->people->lock($value->person_id);
            AlertRow::lock($alertId);
            // Behind the lock: another doctor may have finished it or taken it over while this waited.
            $alert = $this->desk->find($user, $alertId);
            $this->assertMayWrite($user, $alert);

            $this->settleCall($alert, $outcome, $user);
            $now = $this->clock->now();
            $before = $alert->outcome;
            $alert->update(['outcome' => $outcome->value, 'outcome_note_enc' => $note, 'outcome_at' => $now, 'outcome_by' => $user->id,
                ...($before === null ? [] : ['earlier_outcomes_enc' => [...($alert->earlier_outcomes_enc ?? []), self::kept($alert)]])]);
            $this->audit->audit('vault.alert.outcome', $alert, ['outcome_type' => $before], ['outcome_type' => $outcome->value,
                'is_own_side' => in_array($value->person_id, $this->near->of($user), true)]);

            if ($outcome->isFinal()) {
                foreach ($this->receivers->of($alert) as $receiver) {
                    $this->notices->answered($receiver, $alert, $value);
                }
            } elseif ($alert->escalated_at === null) {
                $this->escalate->handle($alert, $value, EscalationReason::NotReached);
            }

            return $alert;
        }, 3);
    }

    /** The doctor who has it, or a supervisor; after "not reached" anybody on duty. */
    private function assertMayWrite(User $user, CriticalAlert $alert): void
    {
        if (! AlertOutcome::isOpen($alert)) {
            throw new VaultProblem('alert_finished', 409);
        }
        if ($alert->acknowledged_at === null) {
            throw new VaultProblem('acknowledge_first', 409);
        }
        if (AlertDesk::isTheirs($alert, ApprovedDoctor::idOf($user))) {
            return;
        }
        $seat = $this->desk->seat($user);
        if ($seat === null) {
            throw new NotFoundHttpException;
        }
        if (! $seat->isSupervisor && $alert->outcome === null) {
            throw new VaultProblem('alert_of_another_doctor', 409);
        }
    }

    /** A call in the app that never came about ends with the outcome, and "called in the app" is only written about one that was held. */
    private function settleCall(CriticalAlert $alert, AlertOutcome $outcome, User $user): void
    {
        $call = $alert->followup_booking_id === null ? null : AlertCall::of($alert->followup_booking_id);
        if ($outcome === AlertOutcome::CalledInApp && $call?->isHeld !== true) {
            throw new VaultProblem('alert_call_not_held', 409);
        }
        if ($call?->isWaiting === true) {
            $this->endCall->handle($call->bookingId, $user);
        }
    }

    /** @return array{outcome: string, at: string, by: string, note: string|null} */
    private static function kept(CriticalAlert $alert): array
    {
        return ['outcome' => (string) $alert->outcome, 'at' => (string) $alert->outcome_at?->toIso8601ZuluString('microsecond'), 'by' => (string) $alert->outcome_by, 'note' => $alert->outcome_note_enc];
    }
}
