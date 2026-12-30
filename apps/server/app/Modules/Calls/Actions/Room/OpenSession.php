<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use Illuminate\Support\Str;

/**
 * The open try of a consult, or a new one (plan-WP-16 decision 2). The caller holds the lock on the consult, so of two who ask at once
 * the second finds the room of the first; the database holds the same rule with a UNIQUE index.
 *
 * Whoever comes first opens the room of a consult that waits. Once the two have talked only a call back opens another one.
 */
final class OpenSession
{
    public function __construct(
        private readonly ConsultRows $rows,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function handle(Consult $consult, CallRole $by): CallSession
    {
        $open = $this->rows->openSession($consult->id);
        if ($open !== null) {
            return $open;
        }
        if ($consult->status !== ConsultStatus::Waiting->value) {
            throw new CallProblem('call_paused');
        }

        return $this->open($consult, $by);
    }

    /**
     * A new room for a call that broke: it answers the open question of the last try with "called again" and has a clock of its own from
     * its first second (decision 17). $by null: the system, because the call server lost the room.
     */
    public function again(Consult $consult, ?User $by): CallSession
    {
        $now = $this->clock->now();
        $last = $this->rows->newestSession($consult->id);
        if ($last !== null && $last->decide_until !== null && $last->decided_at === null) {
            $last->forceFill(['decision' => Decision::CalledAgain->value, 'decided_at' => $now, 'decided_by' => $by?->id, 'decided_by_system' => $by === null])->save();
            CallDrop::query()->where('call_session_id', $last->id)->whereNull('outcome')->update(['outcome' => 'call_back', 'updated_at' => $now]);
        }
        $session = $this->open($consult, CallRole::Doctor);
        // The doctor who calls back has pressed "Start" with it.
        $session->forceFill([
            'started_at' => $now,
            'decide_until' => $consult->status === ConsultStatus::Interrupted->value ? $now->addMinutes($this->settings->int('booking.doctor_drop_hold_minutes')) : null,
        ])->save();

        return $session;
    }

    private function open(Consult $consult, CallRole $by): CallSession
    {
        $id = strtolower((string) Str::uuid7());

        return CallSession::query()->create([
            'id' => $id,
            'consult_id' => $consult->id,
            'attempt_no' => (int) CallSession::query()->where('consult_id', $consult->id)->max('attempt_no') + 1,
            // The name of a room says nothing about the consult, and nobody can guess the next one.
            'livekit_room' => 'c-'.$id.'-'.bin2hex(random_bytes(8)),
            'node' => config()->string('services.livekit.node'),
            'opened_by_role' => $by->value,
        ])->refresh();
    }
}
