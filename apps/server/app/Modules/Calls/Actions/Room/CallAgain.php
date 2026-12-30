<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RingPatient;
use Illuminate\Support\Facades\DB;

/**
 * "Call again" after a break (plan-WP-16 decisions 16 and 17, "Every end" row 15): a new room with a clock of its own from its first
 * second, and the bell. The old tokens die with the old room. Only while the time is held; not after a consent was taken back.
 */
final class CallAgain
{
    public function __construct(
        private readonly PracticeLock $door,
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly OpenSession $sessions,
        private readonly EndCall $end,
        private readonly RingPatient $ring,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem call_runs, consent_withdrawn, hold_over, call_over (409) */
    public function handle(User $doctor, string $consultId): void
    {
        $this->door->assertOpen();
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));

        $old = DB::transaction(function () use ($doctor, $consultId): ?CallSession {
            $consult = $this->rows->lock($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited.
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            $last = $this->rows->newestSession($consultId);
            $this->assertMay($consult, $last);
            $isOpen = $last !== null && $last->ended_at === null;
            if ($isOpen) {
                $now = $this->clock->now();
                $last->forceFill(['ended_at' => $now, 'end_reason' => EndReason::PatientDropped->value])->save();
                CallParticipant::query()->where('call_session_id', $last->id)->where('connected', true)
                    ->update(['connected' => false, 'left_at' => $now, 'removed_at' => $now, 'removed_reason' => 'call_over', 'updated_at' => $now]);
            }
            $this->sessions->again($consult, $doctor);
            ConsultMoved::after($consult);

            return $isOpen ? $last : null;
        }, 3);
        if ($old !== null) {
            $this->end->close($old);
        }
        $this->ring->ifMissing($consultId, $doctor);
    }

    private function assertMay(Consult $consult, ?CallSession $last): void
    {
        if ($consult->status === ConsultStatus::InProgress->value || $consult->status === ConsultStatus::Waiting->value) {
            throw new CallProblem('call_runs');
        }
        if ($consult->status !== ConsultStatus::Interrupted->value || $last === null) {
            throw CallProblem::over();
        }
        if ($last->end_reason === EndReason::ConsentWithdrawn->value) {
            throw new CallProblem('consent_withdrawn');
        }
        if ($last->decided_at !== null || $last->decide_until === null || $last->decide_until->lessThanOrEqualTo($this->clock->now())) {
            throw new CallProblem('hold_over');
        }
    }
}
