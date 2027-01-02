<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Family\InviteFamilyAdult;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Invitations\CancelInvitation;
use App\Modules\Accounts\Actions\Invitations\DeclineInvitation;
use App\Modules\Accounts\Actions\Moves\AcceptOwnAccountMove;
use App\Modules\Accounts\Http\Requests\AcceptInvitationRequest;
use App\Modules\Accounts\Http\Requests\InviteAdultRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\FamilyLists;
use App\Modules\Accounts\Support\FamilySight;
use App\Modules\Accounts\Support\IssuedCode;
use App\Modules\Accounts\Support\Moves\StayOffer;
use App\Modules\Accounts\Support\ReceivedInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** Invitations (plan-WP-08 decision 14, PA-88 and PA-89): inviting a family adult, and answering what came to one's number. */
final class InvitationController
{
    public function create(Request $request, FamilyLists $lists, FamilySight $sight): Response
    {
        $group = $lists->heldGroup(AccountPages::user($request));

        return AccountPages::render('invite-adult', [
            'group' => $group === null ? null : ['groupId' => $group->id, 'name' => $group->name],
            'pending' => $group === null ? [] : $lists->waitingInvitations($group->id),
            'grownDependants' => FamilySight::named($sight->grownDependants($group?->id)),
            'issuedCode' => IssuedCode::take($request, IssuedCode::FAMILY, $group?->id),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'submit' => $group === null ? '/app/family/invitations' : "/app/family/{$group->id}/invitations",
                'back' => '/app/family',
            ],
        ]);
    }

    public function store(InviteAdultRequest $request, InviteFamilyAdult $invite): RedirectResponse
    {
        $group = $request->route('group');
        $issued = $invite->handle(AccountPages::user($request), is_string($group) ? strtolower($group) : null, $request->phone(), $request->relationship(), $request->boolean('agreed'), $request->dependants());
        IssuedCode::put($request, IssuedCode::FAMILY, $issued);

        return redirect()->to('/app/family/invite', 303);
    }

    public function destroy(Request $request, CancelInvitation $cancel): RedirectResponse
    {
        $cancel->family(AccountPages::user($request), strtolower((string) $request->route('group')), strtolower((string) $request->route('invitation')));

        return back(303);
    }

    public function index(Request $request, ReceivedInvitations $received): Response
    {
        return AccountPages::render('invitations', [
            'invitations' => $received->forPage(AccountPages::user($request)),
            'stay' => StayOffer::of(AccountPages::user($request))?->forPage(),
            'actions' => ['back' => '/app/family'],
        ]);
    }

    public function accept(AcceptInvitationRequest $request, AcceptInvitation $accept, AcceptOwnAccountMove $move): RedirectResponse
    {
        if ($request->kind() === 'own_account') {
            $move->handle(AccountPages::user($request), strtolower((string) $request->route('invitation')), $request->ticks(), $request->versions(), (string) ShownLocale::of($request));

            return redirect()->to('/app/family/stay', 303);
        }
        $invitation = $accept->handle(AccountPages::user($request), strtolower((string) $request->route('invitation')), $request->code(), $request->ticks(), $request->versions(), shownLocale: ShownLocale::of($request));

        return redirect()->to($invitation->kind === 'caregiver' ? '/app/caregivers' : '/app/family', 303);
    }

    public function decline(Request $request, DeclineInvitation $decline): RedirectResponse
    {
        $decline->handle(AccountPages::user($request), strtolower((string) $request->route('invitation')));

        return back(303);
    }
}
