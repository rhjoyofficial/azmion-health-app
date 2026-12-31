<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\AfterAlert;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Booking\Support\BookingLabel;
use App\Modules\Booking\Support\BookingNumber;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\GpSpeciality;
use App\Modules\Booking\Support\KindProof;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Calls\Actions\OpenConsult;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The free consult in which a doctor on duty calls the patient of a dangerous value (plan-WP-19 decision 21). The doctor books it, so nothing
 * the patient is asked before a booking is asked here: no price, no place, no time. The patient is rung, and says yes before they come in.
 *
 * It has no slot. Its start is now, so the lists, the room and the end of the call work as for every other consult. Nobody is told
 * "confirmed": the ringing is the news.
 */
final class BookAfterAlert
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingNumber $numbers,
        private readonly OpenConsult $openConsult,
        private readonly MoveConsult $moveConsult,
        private readonly GiveConsultDoctor $giveDoctor,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * Inside the transaction of the caller, who has asked whether the doctor has this alert.
     *
     * @throws BookingProblem own_doctor (409): this doctor is the patient, or acts for them
     */
    public function handle(User $doctor, string $doctorId, ?string $shiftId, string $personId, KindProof $proof): Booking
    {
        BookingKindRule::assertMayBeSold(BookingKind::AlertFollowup, $proof);
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a call after an alert is booked inside the transaction that holds the alert');
        }
        $person = $this->guard->hold($personId);
        $specialityId = GpSpeciality::id() ?? throw new LogicException('no active speciality is general practice');
        $now = $this->clock->now();
        $booking = Booking::query()->create([
            'number' => $this->numbers->next(),
            'person_id' => $personId,
            'booked_by_user_id' => $doctor->id,
            'acting_for' => false,
            'kind' => BookingKind::AlertFollowup->value,
            'critical_alert_id' => $proof->criticalAlertId,
            'mode' => 'video',
            'label' => BookingLabel::for($personId, $doctorId),
            'speciality_id' => $specialityId,
            'doctor_id' => $doctorId,
            'scheduled_start' => $now,
            'status' => BookingStatus::PendingPayment->value,
            'pay_by' => $now,
            'fee_taka' => 0,
            'platform_fee_bp' => 0,
            'rules' => RuleSnapshot::now($this->settings, $specialityId)->toArray(),
            'upazila_id' => $person->upazila_id,
        ]);
        BookingStatusHistory::query()->create([
            'booking_id' => $booking->id, 'from_status' => null, 'to_status' => $booking->status, 'changed_by' => $doctor->id, 'reason' => null, 'changed_at' => $now,
        ]);
        $booking->transitionTo(BookingStatus::Confirmed, 'after_alert', $doctor);
        $this->openConsult->handle($booking->id, $personId, null, $specialityId, $booking->kind, $booking->mode, $booking->label);
        $this->moveConsult->handle($booking->id, 'waiting');
        $this->giveDoctor->handle($booking->id, $doctorId, $shiftId, $booking->label);
        $this->audit->audit('booking.created', $booking, after: [
            'number' => $booking->number, 'kind' => $booking->kind, 'mode' => $booking->mode, 'doctor_id' => $doctorId, 'scheduled_start' => $now, 'fee_taka' => 0,
        ]);

        return $booking;
    }
}
