<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\Family\InviteFamilyAdult;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Invitations\DeclineInvitation;
use App\Modules\Accounts\Http\Requests\AcceptInvitationRequest;
use App\Modules\Accounts\Http\Requests\InviteAdultRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PeopleLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Family invitations of the patient app (spec/05 M02, plan-WP-08 decision 14). The code is in the create answer only. */
final class InvitationsController
{
    public function store(InviteAdultRequest $request, InviteFamilyAdult $invite): JsonResponse
    {
        $issued = $invite->handle(AccountPages::user($request), strtolower((string) $request->route('group')), $request->phone(), $request->relationship(), $request->boolean('agreed'), $request->dependants());

        return response()->json([
            'id' => $issued->invitation->id,
            'phone_masked' => '*******'.$issued->invitation->phone_last3,
            'expires_at' => PeopleLists::iso($issued->invitation->expires_at),
            'code' => $issued->code,
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function accept(AcceptInvitationRequest $request, AcceptInvitation $accept): JsonResponse
    {
        $row = $accept->handle(AccountPages::user($request), strtolower((string) $request->route('invitation')), $request->code(), $request->ticks(), $request->versions(), 'family_adult', ShownLocale::of($request));

        return response()->json(['id' => $row->id, 'status' => $row->status, 'family_id' => $row->family_group_id]);
    }

    public function decline(Request $request, DeclineInvitation $decline): JsonResponse
    {
        $id = strtolower((string) $request->route('invitation'));
        $decline->handle(AccountPages::user($request), $id, 'family_adult');

        return response()->json(['id' => $id, 'status' => 'declined']);
    }
}
