<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The first word in a talk about a doctor's fee, by the doctor or by an admin (plan-WP-11 decision 30, Joy's D11). It is for
 * a scheduled consult in the primary speciality. One offer per doctor may be open. Nothing is charged by an offer.
 */
final class ProposeFee
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly OfferRows $offers,
        private readonly FeeRows $fees,
        private readonly FeeBounds $bounds,
        private readonly FeeDeskGuard $desk,
    ) {}

    /**
     * @throws ModelNotFoundException<Model> this login has no doctor row in a status that may offer
     * @throws ValidationException on mode or fee_taka
     * @throws DoctorProblem offer_open, speciality_first
     */
    public function byDoctor(User $doctor, string $mode, int $feeTaka, ?string $note): DoctorFeeOffer
    {
        return DB::transaction(function () use ($doctor, $mode, $feeTaka, $note): DoctorFeeOffer {
            $id = DoctorRows::ownIds($doctor)->value('id');
            $row = FeeRows::lockDoctor(is_string($id) ? $id : throw new ModelNotFoundException);
            if (! in_array($row->status, OfferRows::MAY_OFFER, true)) {
                throw new ModelNotFoundException;
            }

            return $this->open($doctor, OfferSide::Doctor, $row->id, $mode, $feeTaka, null, $note, null);
        }, 3);
    }

    /**
     * @param  string  $appliesFrom  a Dhaka day, today or later
     *
     * @throws AuthProblem step_up_required
     * @throws ModelNotFoundException<Model>
     * @throws ValidationException on mode, fee_taka or applies_from
     * @throws DoctorProblem own_record, offer_not_possible, speciality_first, future_fee_exists, offer_open
     */
    public function byAdmin(User $admin, string $doctorId, string $mode, int $feeTaka, string $appliesFrom, ?string $note, string $reason): DoctorFeeOffer
    {
        $this->desk->assertFresh();

        return DB::transaction(function () use ($admin, $doctorId, $mode, $feeTaka, $appliesFrom, $note, $reason): DoctorFeeOffer {
            $row = FeeRows::lockDoctor($doctorId);
            $this->desk->assertNotOwn($admin, $doctorId);
            if (! in_array($row->status, OfferRows::MAY_OFFER, true)) {
                throw new DoctorProblem('offer_not_possible', 422, namespace: 'fees');
            }
            FeeBounds::assertStart($appliesFrom, $this->clock->now(), 'applies_from');

            return $this->open($admin, OfferSide::Admin, $doctorId, $mode, $feeTaka, $appliesFrom, $note, $reason);
        }, 3);
    }

    private function open(User $maker, OfferSide $side, string $doctorId, string $mode, int $feeTaka, ?string $appliesFrom, ?string $note, ?string $reason): DoctorFeeOffer
    {
        if (! in_array($mode, FeeKey::MODES, true)) {
            throw ValidationException::withMessages(['mode' => [Words::get('fees.error.choice')]]);
        }
        $this->bounds->assertAmount($feeTaka);
        $specialityId = DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('is_primary', true)->value('speciality_id');
        if (! is_string($specialityId)) {
            throw new DoctorProblem('speciality_first', 422, namespace: 'fees');
        }

        $key = new FeeKey($specialityId, 'scheduled', $mode, $doctorId);
        if ($side === OfferSide::Admin && $this->fees->hasWaiting($key)) {
            throw new DoctorProblem('future_fee_exists', 409, namespace: 'fees');
        }
        $offer = $this->offers->open($maker, $side, $key, $feeTaka, $appliesFrom, OfferRows::words($note));
        $this->audit->audit('fee_offer.made', $offer, [], [
            'doctor_id' => $doctorId, 'speciality_id' => $specialityId, 'booking_kind' => $key->bookingKind, 'mode' => $mode,
            'made_by_side' => $side->value, 'fee_taka' => $feeTaka, 'applies_from' => $appliesFrom, 'status' => 'open',
        ], $reason);
        OfferNotices::send($offer, $side, 'made');

        return $offer;
    }
}
