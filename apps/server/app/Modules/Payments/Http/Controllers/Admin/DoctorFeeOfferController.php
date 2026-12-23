<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\WithdrawFeeOffer;
use App\Modules\Payments\Http\Requests\AdminAnswerRequest;
use App\Modules\Payments\Http\Requests\AdminOfferRequest;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use App\Modules\Payments\Http\Support\FeeToast;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Http\RedirectResponse;

/** The office side of the talk about a doctor's fee, on AD-12 (plan-WP-11 decision 30). An offer is reached through its doctor. */
final class DoctorFeeOfferController
{
    public function store(AdminOfferRequest $request, string $doctor, ProposeFee $propose): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $propose->byAdmin($user, strtolower($doctor), $request->string('mode')->value(), $request->integer('fee_taka'),
            $request->string('applies_from')->value(), $request->note(), $request->string('reason')->trim()->value());

        return FeeToast::back('fees.toast.offer_sent');
    }

    public function answer(AdminAnswerRequest $request, string $doctor, string $offer, AnswerFeeOffer $answer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $said = $request->string('answer')->value();
        $answer->byAdmin($user, self::offer($doctor, $offer)->id, $said, $request->string('reason')->trim()->value(), $request->feeTaka(), $request->appliesFrom());

        return FeeToast::answered($said);
    }

    public function destroy(ReasonRequest $request, string $doctor, string $offer, WithdrawFeeOffer $withdraw): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $withdraw->byAdmin($user, self::offer($doctor, $offer)->id, $request->reason());

        return FeeToast::back('fees.toast.offer_withdrawn');
    }

    private static function offer(string $doctor, string $offer): DoctorFeeOffer
    {
        return DoctorFeeOffer::query()->where('doctor_id', strtolower($doctor))->findOrFail(strtolower($offer));
    }
}
