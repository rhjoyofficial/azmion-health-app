<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use LogicException;

/**
 * The steps of a consult from the opening of the gate on (plan-WP-16, "States"). The caller holds the locks of ConsultRows.
 * `consults_guard` refuses every step that is not in its list; this class only says which columns belong to a step.
 */
final class CallStates
{
    public function __construct(private readonly Clock $clock) {}

    /** The first gate. `started_at` is set once and never again; a later gate brings an interrupted consult back. */
    public function run(Consult $consult): void
    {
        $this->move($consult, ConsultStatus::InProgress, ['started_at' => $consult->started_at ?? $this->clock->now()]);
    }

    public function interrupt(Consult $consult): void
    {
        $this->move($consult, ConsultStatus::Interrupted);
    }

    /**
     * The call is over for good. $outcome null: nobody has decided, the consult stands on the list of the office and the money waits.
     *
     * @param  'enough'|'not_enough'|null  $outcome
     */
    public function end(Consult $consult, ?string $outcome, ?string $note = null): void
    {
        if ($outcome === 'not_enough' && ($note === null || trim($note) === '')) {
            throw new LogicException('"not enough" needs a sentence');
        }
        $this->move($consult, ConsultStatus::Ended, [
            'ended_at' => $this->clock->now(), 'service_outcome' => $outcome, 'service_outcome_note' => $note, 'video_seconds' => $this->pictureSeconds($consult),
        ]);
    }

    /** What all rooms of the consult count together (decision 17): 4 minutes, a break and 4 more are 8. */
    public function togetherSeconds(Consult $consult): int
    {
        return (int) CallSession::query()->where('consult_id', $consult->id)->sum('together_seconds');
    }

    /** Both pictures were sent (decision 12): the row of the doctor in each room holds it. */
    private function pictureSeconds(Consult $consult): int
    {
        return (int) CallSession::query()->join('call_participants as p', 'p.call_session_id', '=', 'call_sessions.id')
            ->where('call_sessions.consult_id', $consult->id)->where('p.role', 'doctor')->sum('p.video_seconds');
    }

    /** @param  array<string, mixed>  $also */
    private function move(Consult $consult, ConsultStatus $to, array $also = []): void
    {
        if ($consult->status === $to->value) {
            return;
        }
        $consult->forceFill(['status' => $to->value, ...$also])->save();
    }
}
