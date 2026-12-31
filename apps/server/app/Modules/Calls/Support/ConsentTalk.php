<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\HearConsultConsent;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Support\Collection;

/**
 * The talk in which a patient says yes by voice (plan-WP-16 decision 24): the two hear each other, the consult still waits, and nothing
 * is recorded before "Patient agreed". What is true about it is asked here.
 */
final class ConsentTalk
{
    public function __construct(
        private readonly RecordingWish $wish,
        private readonly CallBooking $bookings,
        private readonly Sides $sides,
        private readonly MayEnter $mayEnter,
        private readonly HearConsultConsent $consent,
    ) {}

    /** The two talk about the consent, and the consult has not begun. */
    public static function runs(CallSession $session): bool
    {
        return $session->gate_reason === GateReason::ConsentTalk->value && $session->ended_at === null;
    }

    /** May this consult ask for the yes by voice? Somebody booked it for the patient, and there is a recorder that keeps the proof. */
    public function isPossible(Consult $consult): bool
    {
        return $this->wish->hasRecorder() && $this->bookings->facts($consult->booking_id)->actingFor;
    }

    /** @param  Collection<int, CallParticipant>  $there  who is in the room */
    public function giver(Consult $consult, Collection $there): ?User
    {
        $users = User::query()->whereKey($this->sides->patient($there, $consult)->pluck('user_id')->all())->orderBy('id')->get()->toBase();

        return $this->consent->giver($consult->person_id, $users, $this->mayEnter->needsAdult($consult));
    }

    /**
     * From where on both voices are on the recording, in milliseconds of its clock; null: they are not, so nothing is proven.
     *
     * @param  Collection<int, CallParticipant>  $there
     */
    public function heardFrom(CallSession $session, Consult $consult, Collection $there): ?int
    {
        $from = Recording::query()->where('consult_id', $consult->id)->first()?->started_at;
        $voices = RecordingTrack::query()->where('call_session_id', $session->id)->where('kind', 'audio')->where('status', PieceStatus::Active->value)
            ->whereNotNull('started_at')->orderBy('piece_no')->get()->groupBy('call_participant_id');
        $since = static fn (Collection $side) => $side->map(static fn (CallParticipant $one) => $voices->get($one->id)?->min('started_at'))->filter()->min();
        $doctor = $since($this->sides->doctor($there));
        $patient = $since($this->sides->patient($there, $consult));

        return $from === null || $doctor === null || $patient === null ? null : max(0, (int) round($from->diffInMilliseconds(max($doctor, $patient))));
    }
}
