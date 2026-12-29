<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The difference to a dearer doctor, paid without a new booking (plan-WP-13 decisions 31 and 32). Two things are sold under this name, and
 * the id says which:
 *
 * - an open due (`patient_dues.id`), paid alone from the page of dues. The basket has no price of its own, only the due;
 * - a pass that waits for the answer of the patient (`booking_interventions.id`), paid now. The booking moves when the money is there.
 */
final class FeeDifferencePurpose implements CheckoutPurpose
{
    public const string TYPE = 'fee_difference';

    public function __construct(
        private readonly PassDeals $passes,
        private readonly OwnDues $dues,
        private readonly ConsultMoneyReader $reader,
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function assertPayable(User $payer, string $purposeId): void
    {
        $this->mayPay($payer, $purposeId) ?: throw new NotFoundHttpException;
    }

    public function mayPay(User $payer, string $purposeId): bool
    {
        $due = PatientDue::query()->find($purposeId);

        // Whoever owes it may always pay it, also when their access to the person has ended.
        return $due === null ? $this->passes->mayDecide($payer, $purposeId) : $due->payer_user_id === $payer->id || $this->dues->mayPay($payer, $due->person_id);
    }

    /** That of the booking: the buyer knows no other. */
    public function number(string $purposeId): ?string
    {
        $number = DB::table('bookings')->where('id', $this->bookingId($purposeId))->value('number');

        return is_string($number) ? $number : null;
    }

    /** The booking whose price it is; null: no such due and no such pass. */
    public function bookingId(string $purposeId): ?string
    {
        return PatientDue::query()->find($purposeId, ['id', 'booking_id'])->booking_id ?? $this->passes->find($purposeId)?->bookingId;
    }

    public function lock(string $purposeId, ?User $payer = null): void
    {
        $due = PatientDue::query()->find($purposeId, ['id', 'person_id']);
        if ($due !== null) {
            $this->guard->hold($due->person_id);
            if ($payer !== null) {
                $this->signedIn->assert($payer->id);
            }

            return;
        }
        $this->passes->lock($purposeId, $payer);
        $pass = $this->passes->find($purposeId);
        if ($pass !== null) {
            // The entry of the pass reads every basket of the booking. All of row 9 is taken here, in one order.
            $this->reader->hold($pass->bookingId, self::TYPE, $purposeId);
        }
    }

    public function facts(string $purposeId): PurposeFacts
    {
        $due = PatientDue::query()->find($purposeId);
        if ($due !== null) {
            // Nothing is held for them meanwhile, so it is only the time the bank page stays open: as long as for a booking.
            $payBy = $this->clock->now()->addMinutes($this->settings->int('booking.hold_minutes'));

            return new PurposeFacts($due->person_id, $due->status === 'open', $payBy, 0, 0, null, false, isDifference: true, onlyDues: [$due->id]);
        }
        $pass = $this->passes->find($purposeId) ?? throw new NotFoundHttpException;

        return new PurposeFacts($pass->personId, $this->isOpen($pass), $pass->decideBy, max(0, $pass->differenceTaka()), $pass->platformFeeBp, $pass->newDoctorId, false,
            isDifference: true, onlyDues: []);
    }

    /** Whether the due is still open was asked under its lock before (SettlePayment, StartPayment). */
    public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer
    {
        if (PatientDue::query()->whereKey($purposeId)->exists()) {
            return PurposeAnswer::Given;
        }
        $pass = $this->passes->find($purposeId) ?? throw new LogicException("basket {$checkoutId} is for a pass that is gone");

        return $this->isOpen($pass) && $this->passes->accept($purposeId) ? PurposeAnswer::Given : PurposeAnswer::TooLate;
    }

    /**
     * Money is only taken for a pass whose entry can be made (PassBooks::read). Once the share of the first doctor was released, the consult
     * has been; and of a consult with a price that gave nobody a share (a doctor paid by the hour) there is nothing to hand on.
     */
    private function isOpen(PassDeal $pass): bool
    {
        if (! $pass->isOffered || $pass->differenceTaka() <= 0) {
            return false;
        }
        $share = DoctorEarning::query()->where('booking_id', $pass->bookingId)->where('kind', 'consult')->whereNull('ended_at')->first(['id', 'released_at']);

        return $share === null ? $pass->oldTaka === 0 : $share->released_at === null;
    }
}
