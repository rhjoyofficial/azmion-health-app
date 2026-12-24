<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Actions\Fees\WithdrawFutureFee;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use App\Modules\Payments\Http\Requests\SetFeeRequest;
use App\Modules\Payments\Http\Support\FeeToast;
use App\Modules\Payments\Models\FeeSchedule;
use Illuminate\Http\RedirectResponse;

/**
 * The prices of a speciality (AD-13) and of one doctor (AD-12), decisions 26 and 29 of plan-WP-11. A price is reached only
 * through the record it belongs to: the price of a doctor is not found under a speciality, and the other way round.
 */
final class FeeController
{
    public function storeForSpeciality(SetFeeRequest $request, string $speciality, SetFee $set): RedirectResponse
    {
        return $this->store($request, $set, strtolower($speciality), null);
    }

    public function storeForDoctor(SetFeeRequest $request, string $doctor, SetFee $set): RedirectResponse
    {
        return $this->store($request, $set, $request->string('speciality_id')->lower()->value(), strtolower($doctor));
    }

    public function destroyOfSpeciality(ReasonRequest $request, string $speciality, string $fee, WithdrawFutureFee $withdraw): RedirectResponse
    {
        $found = FeeSchedule::query()->whereNull('doctor_id')->where('speciality_id', strtolower($speciality))->findOrFail(strtolower($fee));

        return $this->withdraw($request, $found, $withdraw);
    }

    public function destroyOfDoctor(ReasonRequest $request, string $doctor, string $fee, WithdrawFutureFee $withdraw): RedirectResponse
    {
        return $this->withdraw($request, FeeSchedule::query()->where('doctor_id', strtolower($doctor))->findOrFail(strtolower($fee)), $withdraw);
    }

    private function store(SetFeeRequest $request, SetFee $set, string $specialityId, ?string $doctorId): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $set->handle($user, $specialityId, $request->string('booking_kind')->value(), $request->string('mode')->value(), $doctorId,
            $request->integer('fee_taka'), $request->startsOn(), $request->string('reason')->trim()->value());

        return FeeToast::back('fees.toast.fee_saved');
    }

    private function withdraw(ReasonRequest $request, FeeSchedule $fee, WithdrawFutureFee $withdraw): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $withdraw->handle($user, $fee->id, $request->reason());

        return FeeToast::back('fees.toast.fee_withdrawn');
    }
}
