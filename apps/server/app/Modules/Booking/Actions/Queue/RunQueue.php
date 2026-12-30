<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Booking\Support\QueuePulse;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Doctors\Support\DutySeat;
use App\Modules\Doctors\Support\DutySeats;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One look at the line of "a doctor now" (plan-WP-12 decision 38), in this order: offers nobody answered or whose doctor went; patients
 * whose doctor went; waits that are over; when no shift runs any more, everybody is told and gets the money back; then the offers; then
 * the supervisor hears of patients whom nobody takes.
 *
 * Each patient has a transaction and a catch of their own, so one broken row is reported and the next patient still gets an offer.
 * Two runners at once are harmless: the seat is taken with SKIP LOCKED and written, and the entry moves only from the state it was in.
 */
final class RunQueue
{
    /** So many patients one look goes through; the next look comes 5 seconds later. */
    private const int AT_ONCE = 200;

    public function __construct(
        private readonly DutySeats $seats,
        private readonly DoctorsOnDuty $onDuty,
        private readonly DutyAvailabilityPort $duty,
        private readonly PatientLine $line,
        private readonly NotTheirDoctor $notTheirs,
        private readonly BookingNotices $notices,
        private readonly SettingsService $settings,
        private readonly QueuePulse $pulse,
        private readonly Clock $clock,
    ) {}

    public function handle(): void
    {
        $this->pulse->beat();
        if (! $this->hasWork()) {
            return;
        }
        $this->takeBackOffers();
        $this->takeBackPatients();
        $this->endWaits();
        $shifts = $this->seats->runningShifts(ShiftKind::InstantGp);
        if ($shifts === []) {
            $this->endAll();

            return;
        }
        $this->offer();
        $this->askForHelp($shifts);
    }

    /** Two questions, not one: each has an index of its own, and together they had none (this is asked every 5 seconds, for ever). */
    private function hasWork(): bool
    {
        return QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->exists()
            || QueueEntry::query()->where('status', QueueStatus::Assigned->value)->exists();
    }

    /** Everybody who still waits is told and gets the money back: no shift runs, or the queue is closed by hand. @return int how many */
    public function endAll(): int
    {
        $ended = 0;
        foreach (QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->orderBy('entered_at')->limit(self::AT_ONCE)->pluck('booking_id')->all() as $bookingId) {
            $ended += (int) $this->each(fn (): bool => $this->line->end($bookingId, fn (Booking $booking, ?QueueEntry $entry): ?LineEnd => in_array($entry?->status, QueueStatus::IN_LINE, true)
                ? LineEnd::nobodyCame(RuleSnapshot::of($booking)) : null));
        }

        return $ended;
    }

    /** No answer in time: that doctor is away, so the next patient does not lose the seconds too. A doctor who went off lost only the offer. */
    private function takeBackOffers(): void
    {
        $rows = DB::select(<<<'SQL'
            SELECT q.id, q.duty_shift_id, q.offered_doctor_id FROM queue_entries q
              LEFT JOIN duty_shift_members m ON m.duty_shift_id = q.duty_shift_id AND m.doctor_id = q.offered_doctor_id
             WHERE q.status = 'offered' AND (q.offer_expires_at <= ?::timestamptz OR m.availability IS DISTINCT FROM 'available')
             ORDER BY q.offer_expires_at
            SQL, [PatientLine::text($this->clock->now())]);
        foreach ($rows as $row) {
            $this->each(fn (): bool => $this->takeBack((string) $row->id, (string) $row->duty_shift_id, (string) $row->offered_doctor_id));
        }
    }

    private function takeBack(string $entryId, string $shiftId, string $doctorId): bool
    {
        return DB::transaction(function () use ($entryId, $shiftId, $doctorId): bool {
            $seat = $this->seats->lock($shiftId, $doctorId);
            $isThere = $seat?->availability === DutyAvailability::Available;
            $now = PatientLine::text($this->clock->now());
            $changed = DB::update(<<<'SQL'
                UPDATE queue_entries SET status = 'waiting', offered_doctor_id = NULL, offer_expires_at = NULL, offered_by = NULL, updated_at = ?::timestamptz
                 WHERE id = ? AND status = 'offered' AND offered_doctor_id = ?::uuid AND (offer_expires_at <= ?::timestamptz OR NOT ?::boolean)
                SQL, [$now, $entryId, $doctorId, $now, $isThere ? 'true' : 'false']);
            if ($changed === 0) {
                return false;
            }
            if ($seat !== null && $isThere) {
                $this->duty->markAway($seat->id, 'offer_missed');
            }
            PatientLine::offerGone($doctorId, $entryId);

            return true;
        }, 3);
    }

    /** The doctor said yes and went off before the call began: suspended, the shift ended, or stopped by hand. */
    private function takeBackPatients(): void
    {
        $rows = DB::select(<<<'SQL'
            SELECT q.booking_id FROM queue_entries q JOIN bookings b ON b.id = q.booking_id
              LEFT JOIN duty_shift_members m ON m.duty_shift_id = q.duty_shift_id AND m.doctor_id = q.assigned_doctor_id
             WHERE q.status = 'assigned' AND b.status = 'assigned' AND m.availability IS DISTINCT FROM 'busy' ORDER BY q.assigned_at
            SQL);
        foreach ($rows as $row) {
            $this->each(fn (): bool => $this->line->backInLine((string) $row->booking_id, 'doctor_went', $this->acceptSeconds(),
                still: fn (Booking $booking, QueueEntry $entry, ?DutySeat $seat): bool => $seat?->availability !== DutyAvailability::Busy));
        }
    }

    /** An offer that is out may still be answered; its own seconds are few. */
    private function endWaits(): void
    {
        $due = QueueEntry::query()->where('status', QueueStatus::Waiting->value)->whereRaw('max_wait_until <= ?::timestamptz', [PatientLine::text($this->clock->now())])
            ->orderBy('max_wait_until')->limit(self::AT_ONCE)->pluck('booking_id')->all();
        foreach ($due as $bookingId) {
            $this->each(fn (): bool => $this->line->end($bookingId, fn (Booking $booking, ?QueueEntry $entry): ?LineEnd => $entry?->status === QueueStatus::Waiting->value
                && $entry->max_wait_until->lessThanOrEqualTo($this->clock->now()) ? LineEnd::nobodyCame(RuleSnapshot::of($booking)) : null));
        }
    }

    /** First in line first. Whoever cannot be offered to anybody who is free does not keep the next one waiting. */
    private function offer(): void
    {
        $free = count(array_diff(array_column($this->onDuty->now(ShiftKind::InstantGp), 'doctorId'), $this->holding()));
        foreach ($free === 0 ? [] : $this->waiting() as $entry) {
            if ($this->each(fn (): bool => $this->offerOne($entry->id)) === true && --$free === 0) {
                return;
            }
        }
    }

    /** One patient to the first free doctor who has not said no, holds nobody else and is not on the patient's side. */
    private function offerOne(string $entryId): bool
    {
        return DB::transaction(function () use ($entryId): bool {
            $entry = QueueEntry::query()->findOrFail($entryId);
            $booking = Booking::query()->findOrFail($entry->booking_id);
            $free = array_column($this->onDuty->now(ShiftKind::InstantGp), 'doctorId');
            $without = array_values(array_unique([...$entry->declined_doctor_ids, ...$this->holding(), ...$this->notTheirs->of($booking, $free)]));
            $seat = $this->seats->takeFree(ShiftKind::InstantGp, $without);
            // Read again under the lock of the seat: whoever offered to this doctor a moment ago had it.
            if ($seat === null || in_array($seat->doctorId, $this->holding(), true)) {
                return false;
            }

            return $this->give($entry->id, $seat);
        }, 3);
    }

    /**
     * The offer itself, inside the caller's transaction and with the seat locked: from the runner, or from the supervisor (OfferByHand).
     *
     * @return bool false: the patient does not wait any more, and nothing was written
     */
    public function give(string $entryId, DutySeat $seat, ?string $offeredBy = null): bool
    {
        $now = $this->clock->now();
        $changed = DB::update(<<<'SQL'
            UPDATE queue_entries SET status = 'offered', offered_doctor_id = ?::uuid, duty_shift_id = ?::uuid, offer_expires_at = ?::timestamptz,
                   offered_by = ?::uuid, attention_at = NULL, updated_at = ?::timestamptz
             WHERE id = ? AND status = 'waiting'
            SQL, [$seat->doctorId, $seat->shiftId, PatientLine::text($now->addSeconds($this->acceptSeconds())), $offeredBy, PatientLine::text($now), $entryId]);
        if ($changed === 0) {
            return false;
        }
        $this->seats->offered($seat);
        DB::afterCommit(static fn () => rescue(static fn () => event(new OfferChanged($seat->doctorId, $entryId, isOpen: true))));

        return true;
    }

    /**
     * Patients wait and no doctor is there: the supervisor and the office hear it at once, one time. Doctors are there and none of them
     * may take this patient: one time for each patient.
     *
     * @param  list<string>  $shifts
     */
    private function askForHelp(array $shifts): void
    {
        $present = $this->seats->present(ShiftKind::InstantGp);
        if ($present === []) {
            $this->each(fn (): bool => $this->nobodyIsThere($shifts));

            return;
        }
        // Somebody is there again, so the next time nobody is there is news.
        QueueEntry::query()->where('status', QueueStatus::Waiting->value)->whereNotNull('attention_at')->update(['attention_at' => null]);
        foreach ($this->waiting() as $entry) {
            $this->each(function () use ($entry, $present, $shifts): bool {
                $left = array_diff($present, $entry->declined_doctor_ids);
                if ($left !== [] && array_diff($left, $this->notTheirs->of(Booking::query()->findOrFail($entry->booking_id), array_values($left))) !== []) {
                    return false;
                }
                $this->notices->alarm($entry->priority > 0 ? BookingNotices::STAFF_URGENT_NOBODY_LEFT : BookingNotices::STAFF_NOBODY_LEFT,
                    $this->seats->supervisorsOf($shifts), new NotificationLink('duty_patient', $entry->booking_id), $entry->id);

                return true;
            });
        }
    }

    /** @param  list<string>  $shifts */
    private function nobodyIsThere(array $shifts): bool
    {
        return DB::transaction(function () use ($shifts): bool {
            $wasTold = QueueEntry::query()->where('status', QueueStatus::Waiting->value)->whereNotNull('attention_at')->exists();
            $now = $this->clock->now();
            $told = QueueEntry::query()->where('status', QueueStatus::Waiting->value)->whereNull('attention_at')->update(['attention_at' => $now]);
            if ($told === 0 || $wasTold) {
                return false;
            }
            $this->notices->alarm(BookingNotices::STAFF_NOBODY_THERE, $this->seats->supervisorsOf($shifts), new NotificationLink('duty_queue', $shifts[0]),
                $shifts[0].'.'.$now->getTimestamp(), ['count' => $told]);

            return true;
        }, 3);
    }

    /** @return list<QueueEntry> those who wait, first in line first */
    private function waiting(): array
    {
        return array_values(QueueEntry::query()->where('status', QueueStatus::Waiting->value)->orderByDesc('priority')->orderBy('entered_at')->orderBy('id')
            ->limit(self::AT_ONCE)->get()->all());
    }

    /** @return list<string> the doctors who hold an offer or a patient */
    private function holding(): array
    {
        return array_map(strval(...), array_column(DB::select(<<<'SQL'
            SELECT offered_doctor_id AS id FROM queue_entries WHERE status = 'offered'
            UNION SELECT assigned_doctor_id FROM queue_entries WHERE status = 'assigned'
            SQL), 'id'));
    }

    private function acceptSeconds(): int
    {
        return $this->settings->int('queue.instant.accept_seconds');
    }

    /**
     * @param  Closure(): bool  $work
     * @return bool|null null: it failed and was reported; the next patient goes on
     */
    private function each(Closure $work): ?bool
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException) {
            // Another runner gave this doctor a patient in the same moment: the database let one of the two stand.
            return false;
        } catch (Throwable $fault) {
            report($fault);

            return null;
        }
    }
}
