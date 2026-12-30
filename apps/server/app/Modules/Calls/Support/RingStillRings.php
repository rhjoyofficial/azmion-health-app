<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;

/**
 * Does the doctor still wait for this patient (plan-WP-16, the two steps of a ring)? Asked when the SMS leaves, 30 seconds after the
 * ring and at a second try. The bell itself may be over by then (45 seconds): what counts is that the room is open, the doctor is in
 * it, and nobody of the patient's side has come or said no.
 */
final class RingStillRings implements StillTrue
{
    public function __construct(private readonly Sides $sides) {}

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $ring = CallRing::query()->with('callSession')->find($id);
        $session = $ring?->callSession;
        if ($ring === null || $session === null || $session->ended_at !== null || $ring->declined_at !== null || $ring->answered_at !== null) {
            return false;
        }
        $consult = Consult::query()->findOrFail($session->consult_id);
        $there = CallParticipant::query()->where('call_session_id', $session->id)->where('connected', true)->get();

        return $this->sides->doctor($there)->isNotEmpty() && $this->sides->patient($there, $consult)->isEmpty();
    }
}
