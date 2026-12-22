<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Http\Requests\FamilyNameRequest;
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
}
