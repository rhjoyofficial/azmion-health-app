<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\OwnDues;
use App\Modules\Payments\Support\PaymentProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What WP-19 will bind behind PassDeals, for the tests of the money of a pass (plan-WP-13 decision 32): the same rows and the same locks.
 * Of the booking only the fee moves here; that it also gets the time of the new doctor changes no taka. yesAndOwe(), handOver() and
 * lapse() are the ways in which WP-19 calls PassMoney, each one a transaction of its own as in a request.
 */
final class PassStandIn implements PassDeals
{
    /** Puts it in the place of NoPasses. */
    public static function bind(): self
    {
        app()->instance(PassDeals::class, $deals = new self);

        return $deals;
    }

    /**
     * The doctor hands the booking on. A dearer doctor waits for the patient, 30 minutes long. Whoever ends the booking itself needs the
     * time that is held for the offer (WP-19 OpenOffer); the money alone does not look at it.
     */
    public static function pass(Booking $booking, int $newTaka, ?string $newDoctorId = null, ?string $heldSlotId = null): string
    {
        $now = app(Clock::class)->now();
        $fee = (int) DB::table('bookings')->where('id', $booking->id)->value('fee_taka');

        return (string) BookingIntervention::factory()->pass($fee, $newTaka)->create([
            'booking_id' => $booking->id, 'new_doctor_id' => $newDoctorId ?? CalendarFixtures::doctor(), 'new_slot_id' => $heldSlotId,
            'decision_due_at' => $newTaka > $fee ? $now->addMinutes(30) : null,
        ])->getKey();
    }

    public function find(string $interventionId): ?PassDeal
    {
        $row = DB::table('booking_interventions as i')->join('bookings as b', 'b.id', '=', 'i.booking_id')->where('i.id', $interventionId)->where('i.action', 'pass')
            ->first(['i.*', 'b.person_id', 'b.status', 'b.platform_fee_bp']);
        if ($row === null) {
            return null;
        }
        $until = $row->decision_due_at === null ? null : CarbonImmutable::parse($row->decision_due_at);

        return new PassDeal($row->id, $row->booking_id, $row->person_id, $row->new_doctor_id, (int) $row->old_fee_taka, (int) $row->new_fee_taka, (int) $row->platform_fee_bp,
            $row->patient_decision === 'pending' && $until?->greaterThan(app(Clock::class)->now()) === true && $row->status === 'confirmed', $until);
    }

    public function mayDecide(User $user, string $interventionId): bool
    {
        $pass = $this->find($interventionId);

        return $pass !== null && app(OwnDues::class)->mayPay($user, $pass->personId);
    }

    public function lock(string $interventionId, ?User $payer = null): void
    {
        $booking = Booking::query()->findOrFail(DB::table('booking_interventions')->where('id', $interventionId)->value('booking_id'));
        app(PersonGuard::class)->hold($booking->person_id);
        if ($payer !== null) {
            app(StillSignedIn::class)->assert($payer->id);
        }
        app(SlotDesk::class)->lock((string) $booking->slot_id);
        DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$booking->id]);
    }

    public function accept(string $interventionId): bool
    {
        $pass = $this->find($interventionId);
        if ($pass === null || ! $pass->isOffered) {
            return false;
        }
        DB::table('booking_interventions')->where('id', $interventionId)->update(['patient_decision' => 'accepted', 'decided_at' => app(Clock::class)->now()]);
        $this->move($pass);

        return true;
    }

    public function settled(string $interventionId, string $how, ?string $checkoutId = null, ?string $dueId = null, ?string $refundId = null): void
    {
        $count = DB::table('booking_interventions')->where('id', $interventionId)->whereNull('settlement')
            ->update(['settlement' => $how, 'fee_difference_checkout_id' => $checkoutId, 'patient_due_id' => $dueId, 'refund_id' => $refundId]);
        if ($count !== 1) {
            throw new LogicException("pass {$interventionId} is settled already");
        }
    }

    /** "Yes, and the difference later." The wallet pays what it can. */
    public function yesAndOwe(string $interventionId, User $payer): ?string
    {
        return DB::transaction(function () use ($interventionId, $payer): ?string {
            $this->lock($interventionId, $payer);
            if (! $this->accept($interventionId)) {
                throw new PaymentProblem('offer_over');
            }
            app(PassMoney::class)->settle($interventionId, $payer);

            return $this->settlement($interventionId);
        });
    }

    /** The new doctor costs the same or less: nobody is asked. */
    public function handOver(string $interventionId): ?string
    {
        return DB::transaction(function () use ($interventionId): ?string {
            $this->lock($interventionId);
            $this->move($this->find($interventionId) ?? throw new LogicException('no such pass'));
            app(PassMoney::class)->credit($interventionId);

            return $this->settlement($interventionId);
        });
    }

    /** The time to answer is over. */
    public function lapse(string $interventionId): bool
    {
        return DB::transaction(function () use ($interventionId): bool {
            $this->lock($interventionId);
            $isOver = DB::table('booking_interventions')->where('id', $interventionId)->where('patient_decision', 'pending')
                ->update(['patient_decision' => 'lapsed', 'decided_at' => app(Clock::class)->now()]) === 1;
            if ($isOver) {
                app(PassMoney::class)->lapse($interventionId);
            }

            return $isOver;
        });
    }

    /** How it was settled, as WP-19 reads it again. */
    public function settlement(string $interventionId): ?string
    {
        return DB::table('booking_interventions')->where('id', $interventionId)->value('settlement');
    }

    private function move(PassDeal $pass): void
    {
        DB::table('bookings')->where('id', $pass->bookingId)->update(['fee_taka' => $pass->newTaka]);
    }
}
