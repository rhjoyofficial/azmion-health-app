<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\FeeBounds;
use App\Modules\Payments\Support\FeeDeskGuard;
use App\Modules\Payments\Support\FeeKey;
use App\Modules\Payments\Support\FeeRows;
use App\Modules\Payments\Support\OfferNotices;
use App\Modules\Payments\Support\OfferRows;
use App\Modules\Payments\Support\OfferSide;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The answer to an open offer, always by the other side (plan-WP-11 decision 30): yes, another amount, or no.
 *
 * A yes makes the price in the same transaction, for the speciality, kind and mode of the offer, and both audit rows name
 * each other. If any part of it can not be done, the offer stays open and nothing is written.
 *
 * @phpstan-type Answer array{answer: string, feeTaka?: int|null, appliesFrom?: string|null, reason?: string|null}
 */
final class AnswerFeeOffer
{
    public const string ACCEPT = 'accept';

    public const string COUNTER = 'counter';

    public const string DECLINE = 'decline';

    /** @var list<string> */
    public const array ANSWERS = [self::ACCEPT, self::COUNTER, self::DECLINE];

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly OfferRows $offers,
        private readonly FeeRows $fees,
        private readonly FeeBounds $bounds,
        private readonly FeeDeskGuard $desk,
    ) {}

    /**
     * What the doctor typed with a no is the reason of it; with another amount it is the note of the new offer.
     *
     * @throws ModelNotFoundException<Model> not an offer to this doctor
     * @throws ValidationException on answer or fee_taka
     * @throws DoctorProblem offer_already_answered, doctor_not_approved, offer_speciality_changed, future_fee_exists, fee_just_changed
     */
    public function byDoctor(User $doctor, string $offerId, string $answer, ?int $feeTaka = null, ?string $words = null): void
    {
        $offer = DoctorFeeOffer::query()->whereIn('doctor_id', DoctorRows::ownIds($doctor))->findOrFail($offerId);
        $this->run($offer, OfferSide::Doctor, fn (DoctorFeeOffer $offer, stdClass $row) => match ($answer) {
            self::ACCEPT => $this->accept($offer, $row, $doctor, OfferSide::Doctor, $offer->applies_from?->format('Y-m-d'), null),
            self::COUNTER => $this->counter($offer, $row, $doctor, OfferSide::Doctor, $feeTaka, null, OfferRows::words($words), null),
            self::DECLINE => $this->decline($offer, $doctor, OfferSide::Doctor, OfferRows::words($words), null),
            default => throw ValidationException::withMessages(['answer' => [Words::get('fees.error.choice')]]),
        });
    }

    /**
     * $reason is for the audit log, and the doctor reads it only when the answer is no.
     *
     * @param  string|null  $appliesFrom  a Dhaka day: needed with another amount; none with a yes means today
     *
     * @throws AuthProblem step_up_required
     * @throws ModelNotFoundException<Model>
     * @throws ValidationException on answer, fee_taka, applies_from or reason
     * @throws DoctorProblem own_record, offer_own_side, offer_already_answered, doctor_not_approved, offer_speciality_changed,
     *                       offer_not_possible, future_fee_exists, fee_just_changed
     */
    public function byAdmin(User $admin, string $offerId, string $answer, string $reason, ?int $feeTaka = null, ?string $appliesFrom = null): void
    {
        $this->desk->assertFresh();
        $offer = DoctorFeeOffer::query()->findOrFail($offerId);
        $this->run($offer, OfferSide::Admin, function (DoctorFeeOffer $offer, stdClass $row) use ($admin, $answer, $reason, $feeTaka, $appliesFrom): void {
            $this->desk->assertNotOwn($admin, $offer->doctor_id);
            FeeBounds::assertStart($appliesFrom, $this->clock->now(), 'applies_from');
            match ($answer) {
                self::ACCEPT => $this->accept($offer, $row, $admin, OfferSide::Admin, $appliesFrom, $reason),
                self::COUNTER => $this->counter($offer, $row, $admin, OfferSide::Admin, $feeTaka, $appliesFrom, null, $reason),
                self::DECLINE => $this->decline($offer, $admin, OfferSide::Admin, OfferRows::words($reason)
                    ?? throw ValidationException::withMessages(['reason' => [Words::get('fees.error.reason')]]), $reason),
                default => throw ValidationException::withMessages(['answer' => [Words::get('fees.error.choice')]]),
            };
        });
    }

    /** @param  Closure(DoctorFeeOffer, stdClass): void  $answer */
    private function run(DoctorFeeOffer $offer, OfferSide $side, Closure $answer): void
    {
        DB::transaction(function () use ($offer, $side, $answer): void {
            $row = FeeRows::lockDoctor($offer->doctor_id);
            if ($offer->made_by_side === $side->value) {
                throw new DoctorProblem('offer_own_side', 409, namespace: 'fees');
            }
            $this->offers->claim($offer);
            $answer($offer, $row);
        }, 3);
    }

    private function accept(DoctorFeeOffer $offer, stdClass $row, User $by, OfferSide $side, ?string $appliesFrom, ?string $reason): void
    {
        if ($row->status !== DoctorStatus::Approved->value) {
            throw new DoctorProblem('doctor_not_approved', 409, namespace: 'fees');
        }
        if (DB::table('doctor_specialities')->where('doctor_id', $offer->doctor_id)->where('speciality_id', $offer->speciality_id)->doesntExist()) {
            throw new DoctorProblem('offer_speciality_changed', 409, namespace: 'fees');
        }
        $this->bounds->assertAmount($offer->fee_taka);

        $day = $appliesFrom ?? DhakaTime::date($this->clock->now());
        $key = new FeeKey($offer->speciality_id, $offer->booking_kind, $offer->mode, $offer->doctor_id);
        $fee = $this->fees->begin($key, $offer->fee_taka, $day, $by, $reason, ['offer_id' => $offer->id]);
        $this->offers->close($offer, 'accepted', $by, ['applies_from' => $day, 'fee_schedule_id' => $fee->id]);
        $this->audit->audit('fee_offer.accepted', $offer, ['status' => 'open'], [
            'status' => 'accepted', 'fee_taka' => $offer->fee_taka, 'speciality_id' => $offer->speciality_id, 'booking_kind' => $offer->booking_kind,
            'mode' => $offer->mode, 'applies_from' => $day, 'fee_schedule_id' => $fee->id,
        ], $reason);
        OfferNotices::send($offer->refresh(), $side, 'accepted');
    }

    private function counter(DoctorFeeOffer $offer, stdClass $row, User $by, OfferSide $side, ?int $feeTaka, ?string $appliesFrom, ?string $note, ?string $reason): void
    {
        if (! in_array($row->status, OfferRows::MAY_OFFER, true)) {
            throw $side === OfferSide::Doctor ? new ModelNotFoundException
                : new DoctorProblem('offer_not_possible', 422, namespace: 'fees');
        }
        if ($side === OfferSide::Admin && $appliesFrom === null) {
            throw ValidationException::withMessages(['applies_from' => [Words::get('fees.error.day')]]);
        }
        if ($feeTaka === null || $feeTaka === $offer->fee_taka) {
            throw ValidationException::withMessages(['fee_taka' => [Words::get('fees.error.other_amount')]]);
        }
        $this->bounds->assertAmount($feeTaka);
        $key = new FeeKey($offer->speciality_id, $offer->booking_kind, $offer->mode, $offer->doctor_id);
        if ($side === OfferSide::Admin && $this->fees->hasWaiting($key)) {
            throw new DoctorProblem('future_fee_exists', 409, namespace: 'fees');
        }

        $this->offers->close($offer, 'countered', $by);
        $next = $this->offers->open($by, $side, $key, $feeTaka, $appliesFrom, $note, $offer->thread_id);
        $this->audit->audit('fee_offer.countered', $next, ['fee_taka' => $offer->fee_taka, 'offer_id' => $offer->id], [
            'fee_taka' => $feeTaka, 'speciality_id' => $offer->speciality_id, 'booking_kind' => $offer->booking_kind, 'mode' => $offer->mode,
            'made_by_side' => $side->value, 'applies_from' => $appliesFrom, 'status' => 'open',
        ], $reason);
        OfferNotices::send($next, $side, 'countered');
    }

    private function decline(DoctorFeeOffer $offer, User $by, OfferSide $side, ?string $forTheOther, ?string $reason): void
    {
        $this->offers->close($offer, 'declined', $by, ['answer_reason' => $forTheOther]);
        $this->audit->audit('fee_offer.declined', $offer, ['status' => 'open'],
            ['status' => 'declined', 'fee_taka' => $offer->fee_taka, 'mode' => $offer->mode], $reason);
        OfferNotices::send($offer, $side, 'declined');
    }
}
