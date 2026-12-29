<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Payments\Models\FeeSchedule;
use App\Modules\Payments\Support\FeeBounds;
use App\Modules\Payments\Support\FeeDeskGuard;
use App\Modules\Payments\Support\FeeKey;
use App\Modules\Payments\Support\FeeRows;
use App\Modules\Payments\Support\OfferSide;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin sets the price of a speciality, or of one approved doctor, from now or from a later day (plan-WP-11 decisions 26
 * and 28; FR-PAY-08). Whole taka. What was the price before stays readable for every moment it was in force.
 */
final class SetFee
{
    public function __construct(
        private readonly Clock $clock,
        private readonly FeeRows $rows,
        private readonly FeeBounds $bounds,
        private readonly FeeDeskGuard $desk,
    ) {}

    /**
     * @param  string|null  $startsOn  a Dhaka day; null or today means now
     *
     * @throws AuthProblem step_up_required
     * @throws ValidationException on booking_kind, mode, fee_taka, starts_on or speciality_id
     * @throws DoctorProblem own_record, doctor_not_approved, offer_open, future_fee_exists, fee_just_changed
     * @throws ModelNotFoundException<Model>
     */
    public function handle(User $actor, string $specialityId, string $bookingKind, string $mode, ?string $doctorId, int $feeTaka, ?string $startsOn, string $reason): FeeSchedule
    {
        $this->desk->assertFresh();
        foreach (['booking_kind' => [$bookingKind, FeeKey::KINDS], 'mode' => [$mode, FeeKey::MODES]] as $field => [$value, $known]) {
            if (! in_array($value, $known, true)) {
                throw ValidationException::withMessages([$field => [Words::get('fees.error.choice')]]);
            }
        }
        $key = new FeeKey($specialityId, $bookingKind, $mode, $doctorId);

        return DB::transaction(function () use ($key, $feeTaka, $startsOn, $actor, $reason): FeeSchedule {
            if (DB::table('specialities')->where('id', $key->specialityId)->doesntExist()) {
                throw new ModelNotFoundException;
            }
            if ($key->doctorId !== null) {
                $this->assertDoctor($key, $key->doctorId, $actor);
            }
            $this->bounds->assertAmount($feeTaka);
            FeeBounds::assertStart($startsOn, $this->clock->now(), 'starts_on');

            return $this->rows->begin($key, $feeTaka, $startsOn, $actor, $reason);
        }, 3);
    }

    private function assertDoctor(FeeKey $key, string $doctorId, User $actor): void
    {
        $doctor = FeeRows::lockDoctor($doctorId);
        $this->desk->assertNotOwn($actor, $doctorId);
        if ($doctor->status !== DoctorStatus::Approved->value) {
            throw new DoctorProblem('doctor_not_approved', 409, namespace: 'fees');
        }
        if (DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('speciality_id', $key->specialityId)->doesntExist()) {
            throw ValidationException::withMessages(['speciality_id' => [Words::get('fees.error.not_their_speciality')]]);
        }
        // The doctor's yes to an open offer of the admin side must never meet a price only an admin could clear (decision 30).
        $offered = DB::table('doctor_fee_offers')->where('doctor_id', $doctorId)->where('status', 'open')->where('made_by_side', OfferSide::Admin->value)
            ->where('speciality_id', $key->specialityId)->where('booking_kind', $key->bookingKind)->where('mode', $key->mode)->exists();
        if ($offered) {
            throw new DoctorProblem('offer_open', 409, namespace: 'fees');
        }
    }
}
