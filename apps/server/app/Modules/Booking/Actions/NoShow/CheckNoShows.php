<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\NoShow;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\NoShowParty;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\DoctorsMove;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Doctors\Support\DutySeats;
use App\Modules\Doctors\Support\SlotDesk;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Who did not come (plan-WP-12 decision 41), asked every minute: the booked times that have begun, and the patients of "a doctor now" to
 * whom a doctor said yes. CallPresence says who was in the call. When it does not know, nobody is ever judged absent: a booked time stays
 * as it is, and for a patient of the line the supervisor and the office are called, once.
 *
 * Each patient has a transaction and a catch of their own. Everything that decides is read again under the locks, so whoever left,
 * cancelled or was given to the next doctor a moment ago is not judged by what was true before.
 */
final class CheckNoShows
{
    /** So many one look goes through; the next look comes a minute later. */
    private const int AT_ONCE = 500;

    /** As TellPatientsDoctorIsOutJob: before WP-16 a past consult stays `confirmed` for ever, and older ones people have looked at. */
    private const int LOOK_BACK_DAYS = 7;

    /** The days in which the no-shows of one doctor are counted (spec/08, `noshow.doctor_flag_after_count`). */
    private const int COUNT_DAYS = 30;

    public function __construct(
        private readonly CallPresence $presence,
        private readonly SlotDesk $slots,
        private readonly DutySeats $seats,
        private readonly MoveConsult $moveConsult,
        private readonly PatientLine $line,
        private readonly BookingNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(): void
    {
        $this->bookedTimes();
        $this->patientsOfTheLine();
    }

    /** The newest first: whatever nobody can judge must not stand before what can be judged. */
    private function bookedTimes(): void
    {
        $now = $this->clock->now();
        $begun = Booking::query()->where('status', BookingStatus::Confirmed->value)->whereNotNull('slot_id')->whereNull('doctor_out_since')
            ->where('scheduled_start', '<=', $now)->where('scheduled_start', '>', $now->subDays(self::LOOK_BACK_DAYS))
            ->orderByDesc('scheduled_start')->limit(self::AT_ONCE)->get();
        foreach ($begun as $booking) {
            // Asked once without a lock: most of them are a consult that is only a few minutes old.
            $this->each(fn (): bool => $this->absent($booking, $booking->scheduled_start) !== null && $this->end($booking->id, (string) $booking->slot_id));
        }
    }

    /** Slot, booking, consult, in the order of CancelBooking. */
    private function end(string $bookingId, string $slotId): bool
    {
        return DB::transaction(function () use ($bookingId, $slotId): bool {
            $this->slots->lock($slotId);
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            // Cancelled, moved or begun meanwhile; or its doctor cannot come, which decision 31 ends with a reason of its own.
            if ($booking->status !== BookingStatus::Confirmed->value || $booking->slot_id !== $slotId || $booking->doctor_out_since !== null) {
                return false;
            }
            $party = $this->absent($booking, $booking->scheduled_start);
            if ($party === null) {
                return false;
            }
            $isDoctorsTime = $party === NoShowParty::Patient && $this->settings->bool('noshow.free_after_doctor_move') && DoctorsMove::isUnanswered($booking->moves()->get());
            $owed = $booking->fee_taka === 0 ? null : $party->owed(RuleSnapshot::of($booking), $isDoctorsTime);
            $after = $owed === null ? [] : ['refund_bp' => $owed->bp, 'refund_reason' => $owed->reason->value, 'refund_decided_at' => $this->clock->now()];
            $booking->forceFill($after)->transitionTo($party->status(), self::reason($party));
            $this->slots->free($slotId);
            $this->moveConsult->handle($booking->id, 'cancelled');
            $this->record($booking, $party, $isDoctorsTime);
            $this->audit->audit('booking.ended', $booking, ['status' => BookingStatus::Confirmed->value], ['status' => $booking->status, ...$after]);
            $this->notices->patient($booking, $party->notice());
            // The refund starts with it.
            DB::afterCommit(static fn () => BookingCancelled::dispatch($booking->id));
            if ($party === NoShowParty::Doctor) {
                $this->countDoctor((string) $booking->doctor_id);
            }

            return true;
        }, 3);
    }

    /** The minutes run from the yes of the doctor: an instant consult has no other start. */
    private function patientsOfTheLine(): void
    {
        $entries = QueueEntry::query()->where('status', QueueStatus::Assigned->value)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('bookings')->whereColumn('bookings.id', 'queue_entries.booking_id')->where('bookings.status', BookingStatus::Assigned->value))
            ->orderBy('assigned_at')->limit(self::AT_ONCE)->get();
        foreach ($entries as $entry) {
            $this->each(fn (): bool => $this->judgePatient($entry));
        }
    }

    private function judgePatient(QueueEntry $entry): bool
    {
        $booking = Booking::query()->findOrFail($entry->booking_id);
        if ($this->presence->of($booking->id) === Presence::Unknown) {
            $yes = $entry->assigned_at;

            return $yes !== null && $this->clock->now()->greaterThanOrEqualTo($yes->addMinutes(NoShowParty::Doctor->graceMinutes(RuleSnapshot::of($booking))))
                && $this->callPeople($entry, $yes);
        }

        return match ($this->absent($booking, $entry->assigned_at)) {
            null => false,
            // No no-show: somebody else takes the patient, and only when nobody does is everything owed back.
            NoShowParty::Doctor => $this->line->backInLine($booking->id, self::reason(NoShowParty::Doctor), $this->settings->int('queue.instant.accept_seconds'),
                still: fn (Booking $now, QueueEntry $entry): bool => $this->absent($now, $entry->assigned_at) === NoShowParty::Doctor),
            NoShowParty::Patient => $this->line->end($booking->id, $this->patientDidNotCome(...)),
        };
    }

    /** Under the locks of the line. The record is a new row, so it comes after them. */
    private function patientDidNotCome(Booking $booking, ?QueueEntry $entry): ?LineEnd
    {
        $party = NoShowParty::Patient;
        if ($booking->status !== BookingStatus::Assigned->value || $entry?->status !== QueueStatus::Assigned->value || $this->absent($booking, $entry->assigned_at) !== $party) {
            return null;
        }
        $this->record($booking, $party);

        return new LineEnd($party->status(), QueueStatus::Left, self::reason($party), $booking->fee_taka === 0 ? null : $party->owed(RuleSnapshot::of($booking)), notice: $party->notice());
    }

    /** A doctor said yes and nobody knows what came of it: a person looks, once for each yes. */
    private function callPeople(QueueEntry $entry, CarbonImmutable $yes): bool
    {
        return DB::transaction(function () use ($entry, $yes): bool {
            $isNew = QueueEntry::query()->whereKey($entry->id)->where('status', QueueStatus::Assigned->value)->whereNull('attention_at')
                ->whereRaw('assigned_at = ?::timestamptz', [PatientLine::text($yes)])->update(['attention_at' => $this->clock->now()]) === 1;
            if ($isNew) {
                $this->notices->alarm(BookingNotices::STAFF_SILENT_DOCTOR, $this->seats->supervisorsOf([(string) $entry->duty_shift_id]),
                    new NotificationLink('duty_patient', $entry->booking_id), $entry->id.'.'.$yes->getTimestamp());
            }

            return $isNew;
        }, 3);
    }

    private function absent(Booking $booking, ?CarbonImmutable $from): ?NoShowParty
    {
        return $from === null ? null : NoShowParty::absent($this->presence->of($booking->id), RuleSnapshot::of($booking), $from, $this->clock->now());
    }

    private function record(Booking $booking, NoShowParty $party, bool $isDoctorsTime = false): void
    {
        NoShowRecord::query()->create([
            'booking_id' => $booking->id, 'party' => $party->value, 'detected_at' => $this->clock->now(),
            'rule_snapshot' => $party->rulesUsed(RuleSnapshot::of($booking), $isDoctorsTime), 'fee_taka' => $booking->fee_taka,
        ]);
    }

    /**
     * The office hears of a doctor who often does not come (decision 42). Counted are the last 30 days up to now, without what a person
     * overruled. Told once in each stretch of 30 days of the calendar, so a doctor whom it happens to every day is one notice and not ten.
     */
    private function countDoctor(string $doctorId): void
    {
        $now = $this->clock->now();
        $count = NoShowRecord::query()->join('bookings', 'bookings.id', '=', 'no_show_records.booking_id')->where('no_show_records.party', NoShowParty::Doctor->value)
            ->where('no_show_records.detected_at', '>', $now->subDays(self::COUNT_DAYS))->whereNull('no_show_records.overridden_at')->where('bookings.doctor_id', $doctorId)->count();
        if ($count >= $this->settings->int('noshow.doctor_flag_after_count')) {
            $stretch = intdiv($now->getTimestamp(), self::COUNT_DAYS * 86400);
            $this->notices->alarm(BookingNotices::STAFF_DOCTOR_NO_SHOWS, [], new NotificationLink('doctor', $doctorId), "{$doctorId}.{$stretch}", ['count' => $count]);
        }
    }

    /** The word for the history: that of the debt. */
    private static function reason(NoShowParty $party): string
    {
        return "{$party->value}_no_show";
    }

    /** @param  Closure(): bool  $work */
    private function each(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $fault) {
            // One that fails is reported and does not keep the others waiting.
            report($fault);
        }
    }
}
