<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\FinishConsult;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Facades\DB;

/**
 * "Did the patient get enough?" answered by the doctor, or by the office when the doctor did not (plan-WP-16 decision 17). One answer
 * stands: the second one gets 409 `already_decided`, the same one again is no error.
 */
final class AnswerEnough
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly FinishConsult $finish,
        private readonly EndCall $end,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * The doctor. After the clock has run out the answer is only kept beside the case, and the office still decides.
     *
     * @return bool false: too late, kept as a statement
     *
     * @throws CallProblem already_decided, nothing_to_answer (409), note_missing (422)
     */
    public function byDoctor(User $doctor, string $consultId, bool $isEnough, ?string $note): bool
    {
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        $note = $this->note($isEnough, $note);

        [$inTime, $open] = DB::transaction(function () use ($doctor, $consultId, $isEnough, $note): array {
            $consult = $this->rows->lockWithBooking($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited.
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            $session = $this->rows->newestSession($consultId);
            if ($session?->decision === Decision::ToOffice->value) {
                $this->state($session, $isEnough, $note);

                return [false, null];
            }
            if ($session?->decided_at !== null) {
                return [$this->sameAsBefore($consult, $isEnough), null];
            }
            if ($session === null || $consult->status !== ConsultStatus::Interrupted->value) {
                throw new CallProblem($consult->status === ConsultStatus::InProgress->value ? 'end_first' : 'nothing_to_answer');
            }
            $isOpen = $session->ended_at === null;
            if ($isOpen) {
                // The other one is gone and the room still stands open: the answer closes it.
                $session->forceFill(['ended_at' => $this->clock->now(), 'end_reason' => EndReason::Normal->value])->save();
            }
            $this->finish->decide($consult, $session, $isEnough ? Decision::Enough : Decision::NotEnough, $doctor, $note);

            return [true, $isOpen ? $session : null];
        }, 3);
        if ($open !== null) {
            $this->end->close($open);
        }

        return $inTime;
    }

    /** The office, for a consult that ended without an answer (row 19). The caller has asked for the right. */
    public function byOffice(User $staff, string $consultId, bool $isEnough, string $reason): void
    {
        DB::transaction(function () use ($staff, $consultId, $isEnough, $reason): void {
            $consult = $this->rows->lockWithBooking($consultId);
            $session = $this->rows->newestSession($consultId);
            if ($session?->decision !== Decision::ToOffice->value) {
                throw new CallProblem($session?->decided_at === null ? 'nothing_to_answer' : 'already_decided');
            }
            $this->finish->decide($consult, $session, $isEnough ? Decision::Enough : Decision::NotEnough, $staff, $isEnough ? null : $reason, $reason);
        }, 3);
    }

    private function note(bool $isEnough, ?string $note): ?string
    {
        if ($isEnough) {
            return null;
        }
        $note = trim((string) $note);

        return $note === '' ? throw new CallProblem('note_missing', 422, 'note') : $note;
    }

    /** What the doctor said after the clock. The first word stands. */
    private function state(CallSession $session, bool $isEnough, ?string $note): void
    {
        if ($session->doctor_statement !== null) {
            return;
        }
        $after = ['doctor_statement' => $isEnough ? 'enough' : 'not_enough', 'doctor_statement_note' => $note, 'doctor_statement_at' => $this->clock->now()];
        $session->forceFill($after)->save();
        $this->audit->audit('call.stated_late', $session, after: ['doctor_statement' => $after['doctor_statement']]);
    }

    private function sameAsBefore(Consult $consult, bool $isEnough): bool
    {
        return $consult->service_outcome === ($isEnough ? 'enough' : 'not_enough') ? true : throw new CallProblem('already_decided');
    }
}
