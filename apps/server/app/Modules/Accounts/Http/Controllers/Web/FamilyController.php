<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Http\Requests\FamilyNameRequest;
use App\Modules\Accounts\Http\Requests\TransferHolderRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyLists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The family tab (plan-WP-08 decisions 11 and 16, PA-86): the groups, a new group, leaving, removing, the hand-over. */
final class FamilyController
{
    public function index(Request $request, FamilyLists $lists, Families $families): Response
    {
        $user = AccountPages::user($request);
        $groups = $lists->forPage($user);
        $holds = in_array('holder', array_column($groups, 'viewerRole'), true);

        return AccountPages::render('family', [
            'tabs' => AccountPages::tabs($families->ownPerson($user)),
            'groups' => $groups,
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'create' => '/app/family',
                'addDependant' => $holds ? null : '/app/family/dependants/new',
                'inviteAdult' => $holds ? null : '/app/family/invite',
                'invitations' => '/app/invitations',
            ],
        ]);
    }

    public function store(FamilyNameRequest $request, CreateFamilyGroup $create): RedirectResponse
    {
        $create->handle(AccountPages::user($request), $request->groupName());

        return back(303);
    }

    /** One's own row = leave; another adult's = removed by the holder (decision 16). */
    public function removeMember(Request $request, Families $families, LeaveFamily $leave, RemoveFamilyAdult $remove): RedirectResponse
    {
        $user = AccountPages::user($request);
        [$group, $member] = [strtolower((string) $request->route('group')), strtolower((string) $request->route('member'))];
        $families->isOwnRow($user, $group, $member) ? $leave->handle($user, $group) : $remove->handle($user, $group, $member);

        return redirect()->to('/app/family', 303);
    }

    public function transfer(TransferHolderRequest $request, TransferHolder $transfer): RedirectResponse
    {
        $transfer->handle(AccountPages::user($request), strtolower((string) $request->route('group')), $request->memberId());

        return redirect()->to('/app/family', 303);
    }
}
