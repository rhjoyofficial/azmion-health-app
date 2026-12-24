<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The rows of the talk about a doctor's fee (plan-WP-11 decision 30). Every write stands under the lock of the doctor's row
 * (FeeRows::lockDoctor) and asks once more, in the write itself, that the offer is still open: of two answers one stands.
 */
final class OfferRows
{
    /** The statuses in which an amount may be named; accepting needs `approved`. @var list<string> */
    public const array MAY_OFFER = [
        DoctorStatus::Draft->value, DoctorStatus::Applied->value, DoctorStatus::UnderReview->value,
        DoctorStatus::ChangesRequested->value, DoctorStatus::Approved->value,
    ];

    public function __construct(private readonly Clock $clock) {}

    /**
     * An open offer. $thread is the offer it answers; without one it begins an exchange of its own.
     *
     * @throws DoctorProblem 409 `offer_open`
     */
    public function open(User $maker, OfferSide $side, FeeKey $key, int $feeTaka, ?string $appliesFrom, ?string $note, ?string $threadId = null): DoctorFeeOffer
    {
        $id = (string) Str::uuid7($now = $this->clock->now());
        try {
            DB::insert('INSERT INTO doctor_fee_offers (id, thread_id, doctor_id, speciality_id, booking_kind, mode, made_by_side, made_by, fee_taka, applies_from, note, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $id, $threadId ?? $id, $key->doctorId, $key->specialityId, $key->bookingKind, $key->mode, $side->value, $maker->id,
                $feeTaka, $appliesFrom, $note, FeeRows::text($now), FeeRows::text($now),
            ]);
        } catch (QueryException $e) {
            throw $e->getCode() === '23505' && str_contains($e->getMessage(), 'doctor_fee_offers_one_open_unique')
                ? new DoctorProblem('offer_open', 409, namespace: 'fees') : $e;
        }

        return DoctorFeeOffer::query()->findOrFail($id);
    }

    /**
     * Takes the offer for one answer, before any price is written. The status changes in close(): an accepted offer names
     * its price from the first moment (doctor_fee_offers_accepted_check), and that row does not exist yet.
     *
     * @throws DoctorProblem 409 `offer_already_answered`
     */
    public function claim(DoctorFeeOffer $offer): void
    {
        $this->one(DB::update("UPDATE doctor_fee_offers SET updated_at = updated_at WHERE id = ?::uuid AND status = 'open'", [$offer->id]));
    }

    /**
     * The end of an open offer.
     *
     * @param  array<string, string|null>  $values  answer_reason, applies_from, fee_schedule_id
     *
     * @throws DoctorProblem 409 `offer_already_answered`
     */
    public function close(DoctorFeeOffer $offer, string $status, User $by, array $values = []): void
    {
        $now = FeeRows::text($this->clock->now());
        $this->one(DB::table('doctor_fee_offers')->where('id', $offer->id)->where('status', 'open')
            ->update(['status' => $status, 'answered_by' => $by->id, 'answered_at' => $now, 'updated_at' => $now, ...$values]));
    }

    private function one(int $rows): void
    {
        if ($rows !== 1) {
            throw new DoctorProblem('offer_already_answered', 409, namespace: 'fees');
        }
    }

    /** Free text of a person: trimmed, and null when nothing is left. */
    public static function words(?string $typed): ?string
    {
        $typed = $typed === null ? '' : trim($typed);

        return $typed === '' ? null : $typed;
    }
}
