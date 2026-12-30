<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Support\CallBookingFacts;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\Builder;

/**
 * The call before runs late (plan-WP-16 decision 11, added 30 Dec 2026): the doctor of a booked consult still talks with another patient,
 * or did so until a moment ago and has their own grace to come over. That is no no-show, but only until the start + the grace of the
 * doctor + `noshow.doctor_busy_extra_minutes`.
 *
 * Only a call that really runs counts: its gate has opened, the two are together (a patient who is gone makes it `interrupted`), and a
 * fresh look has seen the doctor in it. So nobody holds a booking by opening an empty room.
 */
final class DoctorStillBusy
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function holdsUp(Consult $consult, CallBookingFacts $facts): bool
    {
        $extra = $this->settings->int('noshow.doctor_busy_extra_minutes');
        $now = $this->clock->now();
        // "A doctor now" counts against nobody, and the line gives the patient to the next doctor sooner than this one comes.
        if ($extra === 0 || $facts->isInstant || $facts->from === null || $consult->doctor_id === null || $now->lessThan($facts->from)
            || $now->greaterThanOrEqualTo($facts->from->addMinutes($facts->doctorGraceMinutes + $extra))) {
            return false;
        }
        $fresh = $now->subSeconds(CallClock::HOLE_SECONDS);

        return CallParticipant::query()->join('call_sessions as s', 's.id', '=', 'call_participants.call_session_id')->join('consults as c', 'c.id', '=', 's.consult_id')
            ->where('c.doctor_id', $consult->doctor_id)->where('c.started_at', '>=', $now->subDay())->where('c.id', '<>', $consult->id)
            ->where('call_participants.role', CallRole::Doctor->value)->whereNotNull('s.gate_opened_at')
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $talks) => $talks->whereNull('s.ended_at')->where('s.last_seen_at', '>=', $fresh)
                    ->where('c.status', ConsultStatus::InProgress->value)->where('call_participants.connected', true))
                ->orWhere(fn (Builder $comesOver) => $comesOver->where('s.ended_at', '>', $now->subMinutes($facts->doctorGraceMinutes))
                    ->whereRaw('call_participants.seen_at >= s.ended_at - make_interval(secs => ?)', [CallClock::HOLE_SECONDS])))
            ->exists();
    }
}
