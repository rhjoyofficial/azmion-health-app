<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\FeeDeskGuard;
use App\Modules\Payments\Support\FeeRows;
use App\Modules\Payments\Support\OfferNotices;
use App\Modules\Payments\Support\OfferRows;
use App\Modules\Payments\Support\OfferSide;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** The side that made an open offer takes it back (plan-WP-11 decision 30). Any admin may do it for the admin side. */
final class WithdrawFeeOffer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OfferRows $offers,
        private readonly FeeDeskGuard $desk,
    ) {}

    /**
     * @throws ModelNotFoundException<Model> not an offer of this doctor
     * @throws DoctorProblem offer_other_side, offer_already_answered
     */
    public function byDoctor(User $doctor, string $offerId): void
    {
        $this->run(DoctorFeeOffer::query()->whereIn('doctor_id', DoctorRows::ownIds($doctor))->findOrFail($offerId), $doctor, OfferSide::Doctor, null);
    }

    /**
     * $reason goes to the audit log only, never to the doctor.
     *
     * @throws AuthProblem step_up_required
     * @throws ModelNotFoundException<Model>
     * @throws DoctorProblem own_record, offer_other_side, offer_already_answered
     */
    public function byAdmin(User $admin, string $offerId, string $reason): void
    {
        $this->desk->assertFresh();
        $this->run(DoctorFeeOffer::query()->findOrFail($offerId), $admin, OfferSide::Admin, $reason);
    }

    private function run(DoctorFeeOffer $offer, User $by, OfferSide $side, ?string $reason): void
    {
        DB::transaction(function () use ($offer, $by, $side, $reason): void {
            FeeRows::lockDoctor($offer->doctor_id);
            if ($side === OfferSide::Admin) {
                $this->desk->assertNotOwn($by, $offer->doctor_id);
            }
            if ($offer->made_by_side !== $side->value) {
                throw new DoctorProblem('offer_other_side', 409, namespace: 'fees');
            }
            $this->offers->close($offer, 'withdrawn', $by);
            $this->audit->audit('fee_offer.withdrawn', $offer, ['status' => 'open'],
                ['status' => 'withdrawn', 'fee_taka' => $offer->fee_taka, 'mode' => $offer->mode], $reason);
            OfferNotices::send($offer, $side, 'withdrawn');
        }, 3);
    }
}
