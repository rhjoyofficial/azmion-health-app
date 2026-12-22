<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Profile\UpdateProfile;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use App\Modules\Accounts\Http\Resources\PersonResource;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * PA-84 / PA-85 the own profile and PA-86 one other person (plan-WP-08 decisions 5, 8 and 48). Thin: BindPerson decides
 * who the person may be, PersonResource which fields show, UpdateProfile which may be saved.
 */
final class ProfileController
{
    public function own(Request $request, PersonResource $resource, PersonAccess $access, SettingsService $settings): Response
    {
        $viewer = AccountPages::user($request);
        $person = BindPerson::person($request);
        $base = "/app/people/{$person->id}";
        $view = $resource->forPage($viewer, $person);

        return AccountPages::render('profile', [
            'tabs' => AccountPages::tabs($person),
            'person' => $view,
            'version' => ETag::forModel($person),
            'editable' => $access->editableFields($viewer, $person->id),
            ...AccountPages::areaChoices(),
            'languages' => AccountPages::languages($request),
            'ownAccountAge' => $settings->int('accounts.own_account_age'),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'saveProfile' => "{$base}/profile",
                'saveIdentity' => "{$base}/identity",
                'showNid' => $view['nidMasked'] === null ? null : "{$base}/identity",
                'addAllergy' => "{$base}/allergies",
                'addCondition' => "{$base}/conditions",
                'changePhone' => '/app/settings/security',
            ],
        ]);
    }

    public function show(Request $request, PersonResource $resource, PersonAccess $access, PeopleLists $lists): Response
    {
        $viewer = AccountPages::user($request);
        $person = BindPerson::person($request);
        $base = "/app/people/{$person->id}";
        $view = $resource->forPage($viewer, $person);
        $editable = $access->editableFields($viewer, $person->id);
        $manages = $access->basis($viewer, $person->id, Scope::Manage) !== null;
        $membership = $lists->commonMembership($viewer, $person);

        return AccountPages::render('family-member', [
            'person' => $view,
            'membership' => $membership,
            'version' => $editable === [] ? null : ETag::forModel($person),
            'editable' => $editable,
            ...AccountPages::areaChoices(in_array('upazila_id', $editable, true)),
            'languages' => AccountPages::languages($request),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'saveProfile' => $editable === [] ? null : "{$base}/profile",
                'saveIdentity' => $manages ? "{$base}/identity" : null,
                'showNid' => ($view['nidMasked'] ?? null) === null ? null : "{$base}/identity",
                'addAllergy' => $manages ? "{$base}/allergies" : null,
                'addCondition' => $manages ? "{$base}/conditions" : null,
                'sharing' => $manages ? "{$base}/sharing" : null,
                'consents' => $manages ? "{$base}/consents" : null,
                'ownAccount' => null,
                'back' => $membership === null ? '/app/caregivers' : '/app/family',
            ],
        ]);
    }

    public function update(ProfileRequest $request, UpdateProfile $update): RedirectResponse
    {
        $update->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->fields(), ETag::sent($request));

        return back(303);
    }
}
