<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\Caregivers\ChangeCaregiverScopes;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Caregivers\InviteCaregiver;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AcceptInvitationRequest;
use App\Modules\Accounts\Http\Requests\CaregiverRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\CaregiverLists;
use App\Modules\Accounts\Support\PeopleLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Caregiver links of the patient app (spec/05 M02, plan-WP-08 decisions 21 and 22). Until it is accepted the id is the
 * invitation's; from then on the link's, which the accept answers. The person of an invitation is the one in the path,
 * the own person included (decision 2), so BindPerson has asked for it.
 */
final class CaregiverLinksController
{
    public function store(CaregiverRequest $request, InviteCaregiver $invite): JsonResponse
    {
        $issued = $invite->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->phone(), $request->scopes(), $request->endPresetDays(), $request->versions(), ShownLocale::of($request));

        return response()->json([
            'id' => $issued->invitation->id,
            'phone_masked' => '*******'.$issued->invitation->phone_last3,
            'expires_at' => PeopleLists::iso($issued->invitation->expires_at),
            'code' => $issued->code,
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function accept(AcceptInvitationRequest $request, AcceptInvitation $accept, CaregiverLinks $links): JsonResponse
    {
        $user = AccountPages::user($request);
        $row = $accept->handle($user, strtolower((string) $request->route('invitation')), $request->code(), [], [], 'caregiver');

        return self::answer($links->live()->where('person_id', $row->person_id)->where('caregiver_user_id', $user->id)->firstOrFail(), $links);
    }

    public function update(CaregiverRequest $request, ChangeCaregiverScopes $change, CaregiverLinks $links): JsonResponse
    {
        return self::answer($change->handle(AccountPages::user($request), self::linkId($request), $request->scopes(), $request->keepsEnd(), $request->endPresetDays()), $links);
    }

    public function destroy(Request $request, EndCaregiverLink $end): Response
    {
        $end->handle(AccountPages::user($request), self::linkId($request));

        return response()->noContent();
    }

    private static function answer(CaregiverLink $link, CaregiverLinks $links): JsonResponse
    {
        return response()->json([
            'id' => $link->id, 'profile_id' => $link->person_id, 'status' => $link->status,
            'scopes' => $links->scopesOf($link), 'valid_until' => CaregiverLists::until($link),
        ]);
    }

    private static function linkId(Request $request): string
    {
        return strtolower((string) $request->route('link'));
    }
}
