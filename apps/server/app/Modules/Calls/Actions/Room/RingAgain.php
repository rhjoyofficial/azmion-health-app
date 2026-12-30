<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Models\User;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RingPatient;

/** The doctor rings once more, after "Start" and while the room is open (plan-WP-16, routes). While it rings a second press does nothing. */
final class RingAgain
{
    public function __construct(private readonly PracticeLock $door, private readonly MayEnter $mayEnter, private readonly RingPatient $ring) {}

    /** @throws CallProblem not_started (409), practice_only, call_service_unavailable (503) */
    public function handle(User $doctor, string $consultId): void
    {
        $this->door->assertOpen();
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        if (! CallSession::query()->where('consult_id', $consultId)->whereNull('ended_at')->whereNotNull('started_at')->exists()) {
            throw new CallProblem('not_started');
        }
        $this->ring->ifMissing($consultId, $doctor);
    }
}
