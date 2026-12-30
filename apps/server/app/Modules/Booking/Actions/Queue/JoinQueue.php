<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Admin\Actions\CheckCoverage;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingNumber;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\GpSpeciality;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Booking\Support\InstantOrder;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Booking\Support\RunningInstant;
use App\Modules\Booking\Support\UnpaidLimit;
use App\Modules\Calls\Actions\OpenConsult;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sells "a doctor now" for one person (plan-WP-12 decisions 34 to 37 and 40): the questions of BookConsult, in its order of locks (the
 * person, the login), and instead of a time the question whether the line is open for this patient. The place in the line comes with the
 * payment (ConfirmBooking); a price of 0 has none, so the patient stands in it at once.
 *
 * The browser names no kind, no priority and no doctor.
 */
final class JoinQueue
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly ConsentStatus $consent,
        private readonly CheckCoverage $coverage,
        private readonly DangerGate $danger,
        private readonly UnpaidLimit $unpaid,
        private readonly RunningInstant $running,
        private readonly InstantDesk $desk,
        private readonly FeeLookup $fees,
        private readonly PaymentDoor $payments,
        private readonly SettingsService $settings,
        private readonly BookingNumber $numbers,
        private readonly OpenConsult $openConsult,
        private readonly ConfirmBooking $confirm,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws BookingProblem payments_not_open, consent_due, already_in_line, too_many_unpaid, instant_closed, instant_no_doctor,
     *                        instant_busy, price_changed (409); outside_coverage, danger_check_due (422)
     * @throws NotFoundHttpException this login does not act for the person
     */
    public function handle(User $booker, string $personId, InstantOrder $order): Booking
    {
        if (! $this->payments->isOpen()) {
            throw new BookingProblem('payments_not_open');
        }

        $bookingId = DB::transaction(function () use ($booker, $personId, $order): string {
            $person = $this->guard->hold($personId);
            $basis = $this->access->side($booker, $personId);
            $this->signedIn->assert($booker->id);
            $this->settings->readAhead([...DangerGate::SETTINGS, ...UnpaidLimit::SETTINGS, 'booking.hold_minutes']);
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            if (! $this->consent->isCurrentFor($personId)) {
                throw new BookingProblem('consent_due');
            }
            $upazilaId = $person->upazila_id;
            if ($upazilaId === null || ! $this->coverage->covers($upazilaId)) {
                throw new BookingProblem('outside_coverage', 422, 'area');
            }
            // The person is locked, so nobody else puts them into the line until we are done. Before the danger check: the second of two who
            // tapped is shown the running one, not asked again.
            $this->assertNotInLine($booker, $personId);
            $danger = $order->isUrgent ? $this->danger->passUrgent($personId, $booker->id, $order->dangerCheckId) : $this->danger->pass($personId, $booker->id, $order->dangerCheckId);
            $this->unpaid->assert($booker);
            $this->assertOpen($order, $booker, $personId);

            $specialityId = GpSpeciality::id() ?? throw new BookingProblem('instant_closed');
            $this->settings->readAhead([...RuleSnapshot::SETTINGS, ...OpenConsult::SETTINGS], SettingScope::lookup(speciality: $specialityId));
            $quote = $this->fees->forSpeciality($specialityId, BookingKind::Instant->value, $order->mode, $this->clock->now());
            if ($quote === null || $quote->feeTaka !== $order->feeShownTaka) {
                throw new BookingProblem('price_changed', field: 'fee', facts: ['fee_taka' => $quote?->feeTaka]);
            }

            $booking = $this->write($booker, $basis, $personId, $upazilaId, $order, $specialityId, $quote, $danger);
            if ($booking->fee_taka === 0) {
                $this->confirm->handle($booking->id, PaidBy::free(), $booker);
            }

            return $booking->id;
        }, 3);

        return Booking::query()->findOrFail($bookingId);
    }

    /** The address only to whoever may open it: a caregiver from whom that consult is hidden hears that there is one, and no more. */
    private function assertNotInLine(User $booker, string $personId): void
    {
        $running = $this->running->of($personId);
        if ($running !== null) {
            throw new BookingProblem('already_in_line', field: 'running', facts: $this->access->sees($booker, $running) ? ['booking_id' => $running->id] : []);
        }
    }

    private function assertOpen(InstantOrder $order, User $booker, string $personId): void
    {
        $state = $this->desk->state($order->isUrgent ? InstantDesk::DANGER : 0, $booker->id, $personId);
        if (! $state->isOpen()) {
            throw new BookingProblem("instant_{$state->word}", field: 'state');
        }
    }

    private function write(User $booker, PersonBasis $basis, string $personId, string $upazilaId, InstantOrder $order, string $specialityId, FeeQuote $quote, string $danger): Booking
    {
        $now = $this->clock->now();
        $booking = Booking::query()->create([
            'number' => $this->numbers->next(),
            'person_id' => $personId,
            'booked_by_user_id' => $booker->id,
            'acting_for' => $basis !== PersonBasis::Own,
            'kind' => BookingKind::Instant->value,
            'mode' => $order->mode,
            // The doctor is not known; AcceptOffer writes the label again.
            'label' => 'first',
            'speciality_id' => $specialityId,
            'status' => BookingStatus::PendingPayment->value,
            'pay_by' => $now->addMinutes($this->settings->int('booking.hold_minutes')),
            'fee_taka' => $quote->feeTaka,
            'fee_schedule_id' => $quote->feeScheduleId,
            'platform_fee_bp' => $quote->platformFeeBp,
            'rules' => RuleSnapshot::now($this->settings, $specialityId)->toArray(),
            'danger_check_id' => $danger === DangerGate::NO_LIST ? null : $order->dangerCheckId,
            'upazila_id' => $upazilaId,
        ]);
        BookingStatusHistory::query()->create([
            'booking_id' => $booking->id, 'from_status' => null, 'to_status' => $booking->status, 'changed_by' => $booker->id, 'reason' => null, 'changed_at' => $now,
        ]);
        $this->openConsult->handle($booking->id, $personId, null, $specialityId, BookingKind::Instant->value, $order->mode, $booking->label);
        $this->audit->audit('booking.created', $booking, after: [
            'number' => $booking->number, 'kind' => $booking->kind, 'mode' => $booking->mode, 'fee_taka' => $booking->fee_taka, 'acting_for' => $booking->acting_for, 'danger_check' => $danger,
        ]);

        return $booking;
    }
}
