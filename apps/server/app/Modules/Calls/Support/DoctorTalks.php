<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallParticipant;

/**
 * Whether this doctor is in a call that really runs: its gate has opened, the two are together, and a fresh look has seen the doctor in
 * it (the same as DoctorStillBusy). A row that was left open says nothing after a minute, so it keeps no desk silent.
 */
final readonly class DoctorTalks
{
    public function __construct(private Clock $clock) {}

    public function now(string $doctorId): bool
    {
        $now = $this->clock->now();

        return CallParticipant::query()->join('call_sessions as s', 's.id', '=', 'call_participants.call_session_id')->join('consults as c', 'c.id', '=', 's.consult_id')
            ->where('c.doctor_id', $doctorId)->where('c.started_at', '>=', $now->subDay())->where('c.status', ConsultStatus::InProgress->value)
            ->where('call_participants.role', CallRole::Doctor->value)->where('call_participants.connected', true)
            ->whereNotNull('s.gate_opened_at')->whereNull('s.ended_at')->where('s.last_seen_at', '>=', $now->subSeconds(CallClock::HOLE_SECONDS))
            ->exists();
    }
}
