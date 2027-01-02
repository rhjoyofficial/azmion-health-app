<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Auth\HelpedLogin;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A consult as the checkout sees it (plan-WP-13 decision 3). The price is the one frozen on the booking (CR-26). */
final class BookingPurpose implements CheckoutPurpose
{
    public const string TYPE = 'booking';

    public function __construct(
        private readonly BookingAccess $access,
        private readonly PersonAccess $people,
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly SlotDesk $slots,
        private readonly YesBeforePaying $yes,
        private readonly DoctorOfOwnSide $ownSide,
        private readonly ConfirmBooking $confirm,
        private readonly HelpedLogin $helped,
        private readonly Clock $clock,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    /** The scopes `bookings` and `payments`, or 404; the yes to the consult, by whoever may say it; and at a booked time a doctor who is not on both sides. */
    public function assertPayable(User $payer, string $purposeId): void
    {
        $this->people->forget();
        $booking = $this->access->openAsPayer($payer, $purposeId);
        if ($booking->slot_id !== null && in_array($booking->status, [BookingStatus::PendingPayment->value, BookingStatus::Expired->value], true)) {
            $this->ownSide->assertNot((string) $booking->doctor_id, $booking->person_id, $payer, 'form');
        }
        // Beside a health worker the yes is a code or is said to the doctor at the start of the call: it does not hold the payment up.
        if ($this->helped->helperOf($payer->id) === null) {
            $this->yes->assertGiven($payer, $booking);
        }
    }

    public function mayPay(User $payer, string $purposeId): bool
    {
        $this->people->forget();
        try {
            $this->access->openAsPayer($payer, $purposeId);

            return true;
        } catch (NotFoundHttpException) {
            return false;
        }
    }

    public function number(string $purposeId): ?string
    {
        $number = Booking::query()->whereKey($purposeId)->value('number');

        return is_string($number) ? $number : null;
    }

    /** Person, login, slot, booking. The booking is written without a change: a row that is only locked does not stop the later one. */
    public function lock(string $purposeId, ?User $payer = null): void
    {
        $seen = Booking::query()->findOrFail($purposeId, ['id', 'person_id', 'slot_id']);
        $this->guard->hold($seen->person_id);
        if ($payer !== null) {
            $this->signedIn->assert($payer->id);
        }
        if ($seen->slot_id !== null) {
            $this->slots->lock($seen->slot_id);
        }
        DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$purposeId]);
    }

    public function facts(string $purposeId): PurposeFacts
    {
        $booking = Booking::query()->findOrFail($purposeId);
        $isOpen = $booking->status === BookingStatus::PendingPayment->value && $booking->pay_by !== null && $booking->pay_by->greaterThan($this->clock->now());

        return new PurposeFacts(
            personId: $booking->person_id,
            wanted: $isOpen,
            payBy: $booking->pay_by,
            feeTaka: $booking->fee_taka,
            platformFeeBp: $booking->platform_fee_bp ?? throw new LogicException("booking {$booking->id} was sold without our share"),
            doctorId: $booking->doctor_id,
            byTheHour: $booking->kind === BookingKind::Instant->value,
            isHelped: $booking->assisted_by_user_id !== null,
        );
    }

    public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer
    {
        $answer = $this->confirm->handle($purposeId, PaidBy::checkout($checkoutId), $payer);
        if ($answer->bought()) {
            Booking::query()->whereKey($purposeId)->toBase()->update(['checkout_id' => $checkoutId]);
        }

        return match ($answer) {
            ConfirmAnswer::Confirmed, ConfirmAnswer::Retaken => PurposeAnswer::Given,
            ConfirmAnswer::TooLate => PurposeAnswer::TooLateOwed,
            ConfirmAnswer::CancelledBefore => PurposeAnswer::CancelledOwed,
            ConfirmAnswer::Already => PurposeAnswer::Already,
        };
    }
}
