<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\HearConsultConsent;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Events\ConsentTakenBack;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;

/**
 * "I take my consent back" while the call runs (plan-WP-16 decision 24, "Every end" row 13): the patient's side or the doctor presses it,
 * the recorder stops with the room, and nobody can call again. The consult has begun, so it is not cancelled: the office looks at it.
 * What was recorded until then stays shut for everybody (MayWatch, OpenPiece).
 */
final class TakeConsentBack
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly HearConsultConsent $consent,
        private readonly ConsentTalk $talk,
        private readonly ConsultRows $rows,
        private readonly EndCall $end,
    ) {}

    /** @throws CallProblem only_patient_side (403), not_started, call_over (409) */
    public function handle(User $user, string $consultId): void
    {
        $this->end->takenBack($consultId, function (Consult $consult, ?CallSession $session) use ($user): void {
            // On the locked row, like every write of a call.
            $role = $this->mayEnter->assert($user, $consult);
            if ($role !== CallRole::Doctor && ! $this->mayEnter->isPatientSide($user, $role, $consult)) {
                throw new CallProblem('only_patient_side', 403);
            }
            if ($session === null || ! in_array($consult->status, ConsultStatus::RUNS, true)) {
                throw $consult->started_at === null && in_array($consult->status, ConsultStatus::OPEN, true) ? new CallProblem('not_started') : CallProblem::over();
            }
            $role === CallRole::Doctor ? $this->heard($consult, $session) : $this->consent->takenBack($user, $consult->person_id, $consult->id);
        });
        ConsentTakenBack::dispatch($consultId);
    }

    /** Heard by the doctor. Without a recording there is no proof of it, and the audit line of the end is all there is. */
    private function heard(Consult $consult, CallSession $session): void
    {
        $there = $this->rows->participants($session->id)->where('connected', true);
        $giver = $this->talk->giver($consult, $there);
        $from = $this->talk->heardFrom($session, $consult, $there);
        if ($giver !== null && $from !== null && $consult->doctor_id !== null) {
            $this->consent->heardBack($giver, $consult->person_id, $consult->id, $consult->doctor_id, $from);
        }
    }
}
