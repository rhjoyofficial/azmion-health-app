<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Console;

use App\Models\User;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\WithdrawFeeOffer;
use App\Modules\Payments\Http\Requests\OwnAnswerRequest;
use App\Modules\Payments\Http\Requests\OwnOfferRequest;
use App\Modules\Payments\Http\Support\FeeToast;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\FeeOffersPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The own fee of an applicant or a doctor: offer, answer, take back (plan-WP-11 decision 30; DoctorFeeOfferPolicy). */
final class OwnFeeOfferController
{
    public function index(Request $request, FeeOffersPage $page): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('console/fee-offers/index', $page->props($user));
    }

    public function store(OwnOfferRequest $request, ProposeFee $propose): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $propose->byDoctor($user, $request->string('mode')->value(), $request->integer('fee_taka'), $request->note());

        return FeeToast::back('fees.toast.offer_sent');
    }

    public function answer(OwnAnswerRequest $request, DoctorFeeOffer $offer, AnswerFeeOffer $answer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $said = $request->string('answer')->value();
        $answer->byDoctor($user, $offer->id, $said, $request->feeTaka(), $request->words());

        return FeeToast::answered($said);
    }

    public function destroy(Request $request, DoctorFeeOffer $offer, WithdrawFeeOffer $withdraw): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $withdraw->byDoctor($user, $offer->id);

        return FeeToast::back('fees.toast.offer_withdrawn');
    }
}
