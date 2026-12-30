<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Actions\Referrals\ProposeReferral;
use App\Modules\Booking\Http\Requests\ApiReferralConsentRequest;
use App\Modules\Booking\Http\Requests\ProposeReferralRequest;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\ReferralAccess;
use Illuminate\Http\JsonResponse;

/** Referrals in the app (spec/05 M04): the doctor proposes, the patient's side answers. The answer names no doctor and no reason. */
final class ReferralsController
{
    public function store(ProposeReferralRequest $request, ProposeReferral $propose): JsonResponse
    {
        return self::answer($propose->handle(AccountPages::user($request), $request->wish()), 201);
    }

    public function consent(ApiReferralConsentRequest $request, string $referral, ReferralAccess $access, AnswerReferral $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $id = strtolower($referral);
        $personId = $access->personOf($id);

        return self::answer($request->boolean('consent')
            ? $answer->yes($user, $personId, $id, $request->integer('version'), $request->string('shown_locale')->toString())
            : $answer->no($user, $personId, $id));
    }

    private static function answer(Referral $referral, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => ['id' => $referral->id, 'status' => $referral->status, 'expires_at' => $referral->expires_at->toIso8601ZuluString()]], $status);
    }
}
