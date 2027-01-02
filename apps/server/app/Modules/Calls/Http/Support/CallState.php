<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Actions\Room\BeginWithoutRecording;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Contracts\AiInCall;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Calls\Support\CallChecklist;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\DoctorStillBusy;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\RecordingShown;
use App\Modules\Calls\Support\RecordingWish;
use App\Modules\Calls\Support\Sides;
use App\Modules\Calls\Support\StorageRoom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a call page asks every ten seconds and after every word of the channel (CallState in calls-pages.d.ts). It reads and changes
 * nothing, and it says what our own rows say: the page never works out for itself who is missing or how long the time is held.
 */
final class CallState
{
    /** So long the answer to a ring counts as news on the page of the doctor. */
    private const int DECLINED_IS_NEWS = 60;

    public function __construct(
        private readonly CallNames $names,
        private readonly Sides $sides,
        private readonly MayEnter $mayEnter,
        private readonly ConsentHolds $consent,
        private readonly CallBooking $bookings,
        private readonly ConsentTalk $talk,
        private readonly RecordingShown $recording,
        private readonly AiInCall $ai,
        private readonly BeginWithoutRecording $without,
        private readonly StorageRoom $room,
        private readonly DoctorStillBusy $busy,
        private readonly EndCall $end,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function of(Consult $consult, string $userId, CallRole $role): array
    {
        $session = CallSession::query()->where('consult_id', $consult->id)->orderByDesc('attempt_no')->first();
        $open = $session?->ended_at === null ? $session : null;
        $people = $open === null ? new Collection : CallParticipant::query()->where('call_session_id', $open->id)->orderBy('joined_at')->orderBy('id')->get();
        $there = $people->where('connected', true)->values();
        $isOver = ! in_array($consult->status, ConsultStatus::OPEN, true);
        $recording = $isOver ? null : $this->recording->of($consult, $open);

        return [
            'now' => self::iso($this->clock->now()),
            'status' => $consult->status,
            'isOver' => $isOver,
            'room' => $open === null ? null : [
                'id' => $open->id,
                'startedAt' => self::iso($open->started_at),
                'hearsSince' => self::iso($open->gate_opened_at),
                'endsAt' => $open->gate_opened_at === null || ConsentTalk::runs($open) ? null : self::iso($open->gate_opened_at->addMinutes($this->settings->int('calls.max_minutes'))),
            ],
            'doctorId' => $consult->doctor_id,
            'waitsFor' => $isOver ? null : $this->waitsFor($consult, $open, $there, $role),
            'people' => $this->people($there, $userId, $consult),
            'me' => $this->me($people, $userId),
            'ring' => $this->ring($open),
            'recording' => $recording,
            // The AI gets the sound of a recording that is kept for more than the proof of a yes by voice. The switch is off by default.
            'aiListens' => $recording === 'runs' && $consult->recording_mode !== RecordingWish::OFF && $this->settings->bool('ai.indicator') && $this->ai->hears($consult->booking_id),
            'consentTalk' => $isOver ? null : $this->consentTalk($open),
            'held' => $consult->status !== ConsultStatus::Interrupted->value || $session === null ? null : [
                'until' => self::iso($session->decide_until),
                'lost' => $open === null ? null : CallDrop::query()->where('call_session_id', $open->id)->whereNull('outcome')->orderByDesc('dropped_at')->value('party'),
            ],
            'doctor' => $role === CallRole::Doctor ? $this->forDoctor($consult, $session, $there) : null,
        ];
    }

    /**
     * The first thing that is missing before the two can hear each other; null when they can.
     *
     * @param  Collection<int, CallParticipant>  $there
     * @return 'doctor'|'doctor_late'|'start'|'consent'|'patient'|'adult'|'gate'|null
     */
    private function waitsFor(Consult $consult, ?CallSession $open, Collection $there, CallRole $role): ?string
    {
        $isDoctorThere = $this->sides->doctor($there)->isNotEmpty();

        return match (true) {
            // Late, and not why: nothing here speaks of another patient.
            ! $isDoctorThere => $role !== CallRole::Doctor && $consult->started_at === null && $this->busy->holdsUp($consult, $this->bookings->facts($consult->booking_id)) ? 'doctor_late' : 'doctor',
            $this->sides->patient($there, $consult)->isEmpty() => 'patient',
            $open !== null && ConsentTalk::runs($open) => 'consent',
            $open?->gate_opened_at !== null => null,
            ! $this->consent->holds($consult->booking_id, $consult->consent_record_id) => 'consent',
            $this->mayEnter->needsAdult($consult) && ! $this->sides->hasAdult($there) => 'adult',
            $open?->started_at === null => 'start',
            default => 'gate',
        };
    }

    /**
     * Everybody who is in the room, on every side (decision 6).
     *
     * @param  Collection<int, CallParticipant>  $there
     * @return list<array{place: string, role: string, name: string|null, isMe: bool}>
     */
    private function people(Collection $there, string $userId, Consult $consult): array
    {
        $names = $this->names->of($there, $consult->doctor_id);

        return array_values($there->map(static fn (CallParticipant $one): array => [
            'place' => $one->livekit_identity, 'role' => $one->role, 'name' => $names[$one->user_id] ?? null, 'isMe' => $one->user_id === $userId,
        ])->all());
    }

    /**
     * @param  Collection<int, CallParticipant>  $people
     * @return array{place: string, isIn: bool, takenOut: string|null}|null
     */
    private function me(Collection $people, string $userId): ?array
    {
        $mine = $people->firstWhere('user_id', $userId);

        return $mine === null ? null : ['place' => $mine->livekit_identity, 'isIn' => $mine->connected, 'takenOut' => $mine->removed_reason];
    }

    /** @return array{id: string, isRinging: bool, endsAt: string|null, declinedAt: string|null}|null the newest ring of the open room, while it is news */
    private function ring(?CallSession $open): ?array
    {
        $ring = $open === null ? null : CallRing::query()->where('call_session_id', $open->id)->orderByDesc('rung_at')->first();
        if ($ring === null) {
            return null;
        }
        $now = $this->clock->now();
        $endsAt = $ring->rung_at->addSeconds($this->settings->int('calls.ring_seconds'));
        $isRinging = $ring->ended_at === null && $endsAt->greaterThan($now);
        $isNews = $ring->declined_at !== null && $ring->declined_at->greaterThan($now->subSeconds(self::DECLINED_IS_NEWS));

        return $isRinging || $isNews
            ? ['id' => $ring->id, 'isRinging' => $isRinging, 'endsAt' => self::iso($endsAt), 'declinedAt' => $isNews ? self::iso($ring->declined_at) : null] : null;
    }

    /** @return array{step: 'talk'|'recorded', until: string|null}|null the yes by voice, and the clock that runs */
    private function consentTalk(?CallSession $open): ?array
    {
        return $open === null || ! ConsentTalk::runs($open) ? null : ['step' => $open->consent_agreed_at === null ? 'talk' : 'recorded', 'until' => self::iso($open->consent_until)];
    }

    /**
     * What only the page of the doctor needs.
     *
     * @param  Collection<int, CallParticipant>  $there
     * @return array<string, mixed>
     */
    private function forDoctor(Consult $consult, ?CallSession $session, Collection $there): array
    {
        $isUndecided = $consult->status === ConsultStatus::Interrupted->value && $session?->decided_at === null;
        $mayAnswerLate = $session?->decision === Decision::ToOffice->value && $session->doctor_statement === null;

        return [
            'passOffered' => $this->consent->passIsOffered($consult->booking_id),
            'consentDue' => ! $this->consent->holds($consult->booking_id, $consult->consent_record_id),
            // "Start" leads to the talk in which the patient says yes (decision 24).
            'byVoice' => ! $this->consent->holds($consult->booking_id, $consult->consent_record_id) && $this->talk->isPossible($consult),
            'mayBeginWithout' => $session !== null && $session->ended_at === null && $session->recorder_asked_at !== null && $this->without->mayBegin($session, $consult, $this->room->isEnough()),
            // "End" now would ask the question of decision 17.
            'endAsks' => $this->end->wouldAsk($consult),
            'question' => $isUndecided ? 'open' : ($mayAnswerLate ? 'late' : null),
            'canCallAgain' => $isUndecided && $session?->end_reason !== EndReason::ConsentWithdrawn->value
                && $session?->decide_until !== null && $session->decide_until->greaterThan($this->clock->now()),
            'callsWithoutAnswer' => $this->callsWithoutAnswer($consult),
            // The adult of a child has left: the call goes on, the doctor decides (decision 6).
            'adultMissing' => $session?->gate_opened_at !== null && $session->ended_at === null && $this->mayEnter->needsAdult($consult) && ! $this->sides->hasAdult($there),
            'outcome' => $consult->service_outcome,
            'checklist' => $this->checklist($consult),
        ];
    }

    /** Rings since the two last heard each other. */
    private function callsWithoutAnswer(Consult $consult): int
    {
        $lastTalk = CallSession::query()->where('consult_id', $consult->id)->whereNotNull('gate_opened_at')->max('attempt_no');

        return CallRing::query()->whereNull('answered_at')->whereIn('call_session_id', CallSession::query()->select('id')->where('consult_id', $consult->id)
            ->when($lastTalk !== null, fn ($after) => $after->where('attempt_no', '>', $lastTalk)))->count();
    }

    /** @return list<array{key: string, state: 'open'|'done'|'not_applicable'}> the point about an adult only for a child */
    private function checklist(Consult $consult): array
    {
        $rows = ConsultChecklistItem::query()->where('consult_id', $consult->id)->get()->keyBy('item_key');
        $points = [];
        foreach (CallChecklist::KEYS as $key) {
            if ($key === CallChecklist::ADULT && ! $this->mayEnter->needsAdult($consult)) {
                continue;
            }
            $row = $rows->get($key);
            $points[] = ['key' => $key, 'state' => $row === null ? 'open' : ($row->not_applicable ? 'not_applicable' : ($row->done_at === null ? 'open' : 'done'))];
        }

        return $points;
    }

    private static function iso(?CarbonImmutable $at): ?string
    {
        return $at?->toIso8601ZuluString();
    }
}
