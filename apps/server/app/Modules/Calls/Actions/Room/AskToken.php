<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Audit\AuditContext;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\CallBookingFacts;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallPlace;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\OwnDoctor;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RightsNow;
use App\Modules\Calls\Support\RoomOpens;
use App\Modules\Calls\Support\Sides;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A place in the room of a consult, and the token for it (plan-WP-16 decisions 4 to 8). The same person gets the same place again, so a
 * second device pushes the first one out; the page asks before it does.
 *
 * The rows are written and committed first, then the call server is asked: a server that is away leaves "wanted to come in" on the
 * place, and nobody is judged absent for it (decision 11).
 */
final class AskToken
{
    public function __construct(
        private readonly PracticeLock $door,
        private readonly MayEnter $mayEnter,
        private readonly CallBooking $bookings,
        private readonly ConsentHolds $consent,
        private readonly OwnDoctor $ownDoctor,
        private readonly ConsultRows $rows,
        private readonly OpenSession $sessions,
        private readonly Sides $sides,
        private readonly CallServer $server,
        private readonly CallToken $tokens,
        private readonly SettingsService $settings,
        private readonly RoomOpens $opens,
        private readonly AuditContext $context,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem */
    public function handle(User $user, string $consultId, bool $takeOver = false): CallPlace
    {
        $this->door->assertOpen();
        // The quick no, without a lock.
        $this->mayComeNow($user, Consult::query()->findOrFail($consultId));

        $given = DB::transaction(function () use ($user, $consultId, $takeOver): ?array {
            $consult = $this->rows->lockForPresence($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited. This role counts.
            $role = $this->mayComeNow($user, $consult);
            if ($this->ownDoctor->callsOff($consult)) {
                return null;
            }
            $session = $this->sessions->handle($consult, $role);
            $people = $this->rows->participants($session->id);
            $this->assertAdult($consult, $role, $people);
            $place = $this->place($session, $user, $role, $people, $takeOver);
            if ($this->mayEnter->isPatientSide($user, $role, $consult)) {
                // Whoever comes in has answered the bell.
                CallRing::query()->where('call_session_id', $session->id)->whereNull('ended_at')
                    ->update(['answered_at' => $this->clock->now(), 'ended_at' => $this->clock->now(), 'updated_at' => $this->clock->now()]);
            }

            return [$consult, $session, $place, $this->rows->participants($session->id)];
        }, 3);
        if ($given === null) {
            $this->ownDoctor->refuse($consultId);
        }
        [$consult, $session, $place, $people] = $given;

        $this->makeRoom($session, $place);
        $there = $people->where('connected', true);
        $bothThere = $this->sides->doctor($there)->isNotEmpty() && $this->sides->patient($there, $consult)->isNotEmpty();

        return new CallPlace(
            config()->string('services.livekit.public_url'),
            $this->tokens->join($session->livekit_room, $place->livekit_identity, RightsNow::of($session, $consult, $bothThere), $this->settings->int('calls.token_minutes')),
            $place->id,
            $session->id,
        );
    }

    private function mayComeNow(User $user, Consult $consult): CallRole
    {
        $role = $this->mayEnter->assert($user, $consult);
        $facts = $this->bookings->facts($consult->booking_id);
        $this->assertTime($consult, $facts);
        $this->assertConsent($consult, $facts, $role);

        return $role;
    }

    private function assertOpen(Consult $consult): void
    {
        if (! in_array($consult->status, ConsultStatus::OPEN, true)) {
            throw CallProblem::over();
        }
    }

    private function assertTime(Consult $consult, CallBookingFacts $facts): void
    {
        $this->assertOpen($consult);
        // "A doctor now" without a doctor yet: there is nobody to wait for in a room.
        $opens = $facts->from === null ? null : $this->opens->at($facts->from, $facts->isInstant);
        if ($opens === null) {
            throw new CallProblem('no_doctor_yet');
        }
        if ($this->clock->now()->lessThan($opens)) {
            throw new CallProblem('too_early', facts: ['opens_at' => $opens->toIso8601ZuluString()], values: ['time' => DateFormat::dateTime($opens)]);
        }
    }

    /** Without a consent that still counts only a consult somebody booked for the patient goes on: its yes is given by voice (WP-16b). */
    private function assertConsent(Consult $consult, CallBookingFacts $facts, CallRole $role): void
    {
        if ($role !== CallRole::Doctor && ! $facts->actingFor && ! $this->consent->holds($consult->booking_id, $consult->consent_record_id)) {
            throw new CallProblem('consent_required', 422, 'consent');
        }
    }

    /** @param  Collection<int, CallParticipant>  $people */
    private function assertAdult(Consult $consult, CallRole $role, Collection $people): void
    {
        $waitsForAdult = $role->isGuest() || $role === CallRole::Caregiver || $role === CallRole::HealthWorker;
        if ($waitsForAdult && $this->mayEnter->needsAdult($consult) && ! $this->sides->hasAdult($people->where('connected', true))) {
            throw new CallProblem('adult_missing', 422);
        }
    }

    /** @param  Collection<int, CallParticipant>  $people */
    private function place(CallSession $session, User $user, CallRole $role, Collection $people, bool $takeOver): CallParticipant
    {
        $device = $this->context->deviceSessionId();
        $place = $people->firstWhere('user_id', $user->id);
        if ($place !== null && $place->connected && $place->device_session_id !== $device && ! $takeOver) {
            throw new CallProblem('other_device');
        }
        if ($place?->connected !== true && $people->where('connected', true)->count() >= $this->settings->int('calls.max_people')) {
            throw new CallProblem('room_full');
        }
        if ($place === null) {
            $id = strtolower((string) Str::uuid7());
            // The call server learns this id and no name (decision 3).
            $place = new CallParticipant(['id' => $id, 'call_session_id' => $session->id, 'user_id' => $user->id, 'livekit_identity' => $id]);
        }
        $place->forceFill(['role' => $role->value, 'token_at' => $this->clock->now(), 'device_session_id' => $device, 'removed_at' => null, 'removed_reason' => null])->save();

        return $place;
    }

    /** Asked until a look has seen the room; making it twice is one room. */
    private function makeRoom(CallSession $session, CallParticipant $place): void
    {
        if ($session->last_seen_at !== null) {
            return;
        }
        try {
            $this->server->createRoom($session->livekit_room);
        } catch (CallServerAway) {
            CallParticipant::query()->whereKey($place->id)->update(['tried_at' => $this->clock->now(), 'tried_reason' => 'no_service']);
            throw CallProblem::away();
        }
    }
}
