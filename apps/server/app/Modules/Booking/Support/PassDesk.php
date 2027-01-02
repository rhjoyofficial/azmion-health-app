<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Actions\HoldConsult;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Enums\SlotStatus;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Contracts\PassDeals;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The passes as the money sees them (plan-WP-13 decision 32, plan-WP-19 decision 17): Payments asks here what a pass costs, whether it is
 * still offered and who may answer, and says when the difference is paid. AnswerPass takes the same locks and the same yes.
 */
final class PassDesk implements PassDeals
{
    /** The patient's side answers a dearer doctor. */
    private const string DECIDE = 'payments.fee_difference.decide';

    public function __construct(
        private readonly Interventions $interventions,
        private readonly PassPrice $prices,
        private readonly BookingAccess $access,
        private readonly PersonAccess $people,
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly UpcomingBookings $upcoming,
        private readonly TimesOfBooking $times,
        private readonly SlotDesk $slots,
        private readonly HoldConsult $consult,
        private readonly MoveByDoctor $move,
        private readonly NotTheirDoctor $notTheirs,
        private readonly Clock $clock,
    ) {}

    public function find(string $interventionId): ?PassDeal
    {
        $pass = $this->passOf($interventionId);
        $booking = $pass === null ? null : Booking::query()->find($pass->bookingId);
        if ($pass === null || $booking === null) {
            return null;
        }

        return new PassDeal(
            id: $pass->id, bookingId: $booking->id, personId: $booking->person_id, newDoctorId: (string) $pass->newDoctorId,
            oldTaka: (int) $pass->oldFeeTaka, newTaka: (int) $pass->newFeeTaka, platformFeeBp: $this->prices->of($booking, $pass)->platformFeeBp ?? (int) $booking->platform_fee_bp,
            isOffered: $this->isOpen($pass, $booking), decideBy: $pass->decisionDueAt,
        );
    }

    /** The scopes `bookings` and `payments` of the person, and never a booking that is hidden from this login. */
    public function mayDecide(User $user, string $interventionId): bool
    {
        $pass = $this->passOf($interventionId);
        if ($pass === null || ! $user->can(self::DECIDE)) {
            return false;
        }
        $this->people->forget();
        try {
            $this->access->openAsPayer($user, $pass->bookingId);

            return true;
        } catch (NotFoundHttpException) {
            return false;
        }
    }

    public function lock(string $interventionId, ?User $payer = null): void
    {
        $pass = $this->passOf($interventionId) ?? throw new LogicException("there is no pass {$interventionId}");
        $seen = Booking::query()->findOrFail($pass->bookingId, ['id', 'person_id', 'slot_id']);
        $this->guard->hold($seen->person_id);
        if ($payer !== null) {
            $this->signedIn->assert($payer->id);
        }
        $this->times->lock($seen->id, [$seen->slot_id]);
        DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$seen->id]);
        $this->consult->handle($seen->id);
    }

    public function accept(string $interventionId): bool
    {
        $pass = $this->passOf($interventionId);
        $booking = $pass === null ? null : Booking::query()->find($pass->bookingId);
        if ($pass === null || $booking === null || $pass->newSlotId === null || ! $this->isOpen($pass, $booking)
            || $this->consult->handle($booking->id) !== 'waiting'
            // Whoever ends an offer lets its time go in the same transaction, so a held one is still ours.
            || $this->slots->lock($pass->newSlotId) !== SlotStatus::Held
            || ! $this->bookable->is($booking->person_id) || $this->upcoming->clashes($booking->person_id, $pass->newSlotId, $booking->id)
            || ! $this->interventions->decide($pass->id, Intervention::ACCEPTED)) {
            return false;
        }
        $this->move->handle($booking, $pass, null);

        return true;
    }

    public function settled(string $interventionId, string $how, ?string $checkoutId = null, ?string $dueId = null, ?string $refundId = null): void
    {
        $this->interventions->settled($interventionId, $how, $checkoutId, $dueId, $refundId);
    }

    private function passOf(string $interventionId): ?Intervention
    {
        $found = $this->interventions->find($interventionId);

        return $found?->action === DoctorOutOrder::PASS ? $found : null;
    }

    /**
     * May the patient still say yes? No doctor sits on both sides of a call, so the question of the offer (ActForDoctor) is asked again at each
     * yes, by the same rule: the doctor may have come to the patient's side since. Whoever decides by it holds the person (lock()).
     */
    private function isOpen(Intervention $pass, Booking $booking): bool
    {
        return $pass->isPending() && $pass->decisionDueAt !== null && $pass->decisionDueAt->greaterThan($this->clock->now())
            && $booking->status === BookingStatus::Confirmed->value && $booking->doctor_id === $pass->doctorId
            && $this->notTheirs->of($booking, [(string) $pass->newDoctorId]) === [];
    }
}
