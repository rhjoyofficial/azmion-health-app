<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Http\Requests\PassDecisionRequest;
use App\Modules\Booking\Http\Support\DoctorOutPart;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The twin of Web\NewDoctorController for the app (spec/05 M08): the open offer of a dearer doctor, and the answer. */
final class PassOfferController
{
    public function show(Request $request, string $booking, BookingAccess $access, DoctorOutPart $part): JsonResponse
    {
        $user = AccountPages::user($request);
        $page = $part->page($user, $access->openAsSide($user, $booking));
        $offer = $page['offer'] ?? null;
        if ($page === null || $offer === null) {
            throw new NotFoundHttpException;
        }

        return new JsonResponse(['data' => [
            'id' => $offer['id'],
            'doctor' => ['name' => $page['newDoctor']['name'] ?? null, 'title' => $page['newDoctor']['title'] ?? null, 'bmdc_number' => $page['newDoctor']['bmdcNumber'] ?? null],
            'speciality' => $page['booking']['doctor']['speciality'],
            'old_fee_taka' => $page['oldTaka'],
            'new_fee_taka' => $page['newTaka'],
            'difference_taka' => $offer['differenceTaka'],
            'wallet_taka' => $offer['walletTaka'],
            'left_taka' => $offer['leftTaka'],
            'due_allowed' => $offer['dueAllowed'],
            'checked_until' => $offer['checkedUntil'],
            'may_accept' => $offer['acceptUrl'] !== null,
            'decision_due_at' => $offer['until'],
            'consent' => $page['consent'] === null ? null : ['version' => $page['consent']['version'], 'locale' => $page['consent']['locale'], 'title' => $page['consent']['title'], 'body' => $page['consent']['body']],
        ]]);
    }

    public function decide(PassDecisionRequest $request, string $booking, BookingAccess $access, AnswerPass $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $opened = $access->openAsSide($user, $booking);
        if ($request->input('decision') === 'decline') {
            $answer->decline($user, $opened->person_id, $opened->id, $request->offerId());

            return self::answer('declined');
        }
        if (! $request->paysNow()) {
            $answer->payLater($user, $opened->person_id, $opened->id, $request->offerId(), $request->shownConsent());

            return self::answer('accepted');
        }
        $started = $answer->payNow($user, $opened->person_id, $opened->id, $request->offerId(), $request->shownConsent(), $request->boolean('use_wallet'), $request->integer('total'), $request->boolean('instead'));

        return self::answer($started->isPaid() ? 'accepted' : 'waits_for_payment', ['checkout_id' => $started->checkoutId, 'payment_id' => $started->paymentId, 'address' => $started->address]);
    }

    /** @param  array{checkout_id: string, payment_id: string|null, address: string|null}|null  $payment */
    private static function answer(string $state, ?array $payment = null): JsonResponse
    {
        return new JsonResponse(['data' => ['state' => $state, 'payment' => $payment]]);
    }
}
