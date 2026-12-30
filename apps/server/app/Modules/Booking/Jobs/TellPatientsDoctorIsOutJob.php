<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\CannotCome;
use App\Modules\Doctors\Support\SlotDesk;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every 5 minutes, and at once when a doctor loses times that patients hold (plan-WP-12 decision 31). Three passes:
 *
 *   1. a marked booking whose doctor can come after all: the mark goes, nobody is told, and who was called stays written;
 *   2. a paid booking whose doctor cannot come: it is marked, and the patient's side and the office are told, once;
 *   3. a marked booking whose consult should begin and that nobody moved or cancelled: it ends with everything owed back.
 *
 * Doctors\Support\CannotCome decides by the cause; the mark of the reconcile only names the candidates. Each booking has a
 * transaction of its own, slot first, and everything is asked again under the locks, so two runs side by side do no harm.
 *
 * With $slotIds (from the listener) it does the second pass alone, for these times.
 */
final class TellPatientsDoctorIsOutJob implements ShouldQueue
{
    use Queueable;

    /** Far more than there should ever be: more is a warning, and the next run goes on. */
    private const int AT_ONCE = 2000;

    /** A doctor who fell out just before the start, between two runs: the patient waits for nobody. Later than that it is a consult of the past. */
    private const int JUST_BEGUN_MINUTES = 15;

    /** A mark older than this has been looked at by people: before WP-16 a past consult stays `confirmed` for ever. */
    private const int LOOK_BACK_DAYS = 7;

    /** Below the time after which the queue gives a job to a second worker. What is left waits for the next run: each booking is finished alone. */
    public int $timeout = 80;

    /** @param  list<string>|null  $slotIds */
    public function __construct(public readonly ?array $slotIds = null) {}

    public function handle(CannotCome $cannotCome, SlotDesk $slots, CancelBooking $cancel, BookingNotices $notices, AuditLogger $audit, Clock $clock): void
    {
        if ($this->slotIds !== null) {
            $this->tell($this->slotIds, $cannotCome, $slots, $notices, $audit, $clock);

            return;
        }
        $rows = $this->marked($clock)->orderBy('scheduled_start')->limit(self::AT_ONCE)->get(['id', 'slot_id']);
        $out = array_flip($cannotCome->among(array_values($rows->pluck('slot_id')->all())));
        $this->each($rows->reject(fn (Booking $one): bool => isset($out[(string) $one->slot_id])), $slots, $cannotCome,
            fn (Booking $booking, bool $isOut) => $isOut ? null : $this->unmark($booking, $audit));

        $this->tell($cannotCome->candidates($clock->now()->subMinutes(self::JUST_BEGUN_MINUTES), self::AT_ONCE), $cannotCome, $slots, $notices, $audit, $clock);

        foreach ($this->marked($clock)->where('scheduled_start', '<=', $clock->now())->orderBy('scheduled_start')->limit(self::AT_ONCE)->pluck('id') as $bookingId) {
            $this->end((string) $bookingId, $cancel);
        }
    }

    /** @return Builder<Booking> */
    private function marked(Clock $clock): Builder
    {
        return Booking::query()->where('status', BookingStatus::Confirmed->value)->whereNotNull('doctor_out_since')
            ->where('scheduled_start', '>', $clock->now()->subDays(self::LOOK_BACK_DAYS));
    }

    /** @param  list<string>  $slotIds */
    private function tell(array $slotIds, CannotCome $cannotCome, SlotDesk $slots, BookingNotices $notices, AuditLogger $audit, Clock $clock): void
    {
        if (count($slotIds) >= self::AT_ONCE) {
            Log::warning('booking.many_times_outside_the_plan', ['count' => count($slotIds)]);
        }
        $rows = Booking::query()->where('status', BookingStatus::Confirmed->value)->whereNull('doctor_out_since')
            ->where('scheduled_start', '>', $clock->now()->subMinutes(self::JUST_BEGUN_MINUTES))->whereIn('slot_id', $cannotCome->among($slotIds))
            ->orderBy('scheduled_start')->get(['id', 'slot_id']);
        $this->each($rows, $slots, $cannotCome, fn (Booking $booking, bool $isOut) => $isOut ? $this->mark($booking, $clock, $notices, $audit) : null);
    }

    /**
     * @param  iterable<Booking>  $rows
     * @param  Closure(Booking, bool): mixed  $work  gets the booking as it is under the locks and whether its doctor is out
     */
    private function each(iterable $rows, SlotDesk $slots, CannotCome $cannotCome, Closure $work): void
    {
        foreach ($rows as $row) {
            try {
                DB::transaction(function () use ($row, $slots, $cannotCome, $work): void {
                    $slots->lock((string) $row->slot_id);
                    $booking = Booking::query()->whereKey($row->id)->lockForUpdate()->first();
                    // Moved or cancelled meanwhile: they have answered.
                    if ($booking !== null && $booking->status === BookingStatus::Confirmed->value && $booking->slot_id === $row->slot_id) {
                        $work($booking, $cannotCome->is((string) $booking->slot_id));
                    }
                }, 3);
            } catch (Throwable $e) {
                // One booking that fails does not keep the news from the others.
                report($e);
            }
        }
    }

    /**
     * Quiet while the patient is asked whether another doctor may take the consult (plan-WP-19 decision 16): "choose another time" beside
     * that question would contradict it. When it ends without a yes, the booking comes back here.
     */
    private function mark(Booking $booking, Clock $clock, BookingNotices $notices, AuditLogger $audit): void
    {
        if ($booking->doctor_out_since !== null || app(Interventions::class)->pendingOf($booking->id) !== null) {
            return;
        }
        $now = $clock->now();
        // A new absence is a new call, so an old "called" goes.
        $booking->forceFill(['doctor_out_since' => $now, 'doctor_out_called_at' => null, 'doctor_out_called_by' => null])->save();
        $audit->audit('booking.doctor_out', $booking, ['doctor_out_since' => null], ['doctor_out_since' => $now]);
        // It has begun: the end of the third pass is the news, not a choice that is gone.
        if ($booking->scheduled_start !== null && $booking->scheduled_start->greaterThan($now)) {
            $notices->patient($booking, BookingNotices::DOCTOR_CANNOT_COME);
            $notices->office($booking, BookingNotices::FOR_OFFICE_DOCTOR_OUT);
        }
    }

    private function unmark(Booking $booking, AuditLogger $audit): void
    {
        $since = $booking->doctor_out_since;
        if ($since === null) {
            return;
        }
        $booking->forceFill(['doctor_out_since' => null])->save();
        $audit->audit('booking.doctor_back', $booking, ['doctor_out_since' => $since], ['doctor_out_since' => null]);
    }

    private function end(string $bookingId, CancelBooking $cancel): void
    {
        try {
            $cancel->handle($bookingId, CancelBy::doctorOut());
        } catch (BookingProblem) {
            // Moved, cancelled or the doctor came back between the list and the locks.
        } catch (Throwable $e) {
            report($e);
        }
    }
}
