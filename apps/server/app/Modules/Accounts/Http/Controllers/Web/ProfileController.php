<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Audit\AccessLogger;
use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Profile\SaveIdentity;
use App\Modules\Accounts\Actions\Profile\UpdateProfile;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\IdentityRequest;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Http\Resources\PersonResource;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\FamilySight;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Http\JsonResponse;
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

    public function show(Request $request, PersonResource $resource, PersonAccess $access, PeopleLists $lists, ConsentRows $consent, BirthDate $age, PersonGuard $guard, FamilySight $sight): Response
    {
        $viewer = AccountPages::user($request);
        $person = BindPerson::person($request);
        $base = "/app/people/{$person->id}";
        $view = $resource->forPage($viewer, $person);
        $editable = $access->editableFields($viewer, $person->id);
        $basis = $access->basis($viewer, $person->id, Scope::Manage);
        $manages = $basis !== null;
        $membership = $lists->commonMembership($viewer, $person);

        return AccountPages::render('family-member', [
            'person' => $view,
            'membership' => $membership,
            'version' => $editable === [] ? null : ETag::forModel($person),
            'editable' => $editable,
            ...AccountPages::areaChoices(in_array('upazila_id', $editable, true)),
            'languages' => AccountPages::languages($request),
            'declaration' => in_array('birth_date', $editable, true) ? ConsentPages::documents($consent->current(AddDependant::DECLARATION))[0] : null,
            'seenBy' => in_array('birth_date', $editable, true) ? FamilySight::named($sight->othersOf($viewer, $person->id)) : [],
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'saveProfile' => $editable === [] ? null : "{$base}/profile",
                'saveIdentity' => $manages ? "{$base}/identity" : null,
                'showNid' => ($view['nidMasked'] ?? null) === null ? null : "{$base}/identity",
                'addAllergy' => $manages ? "{$base}/allergies" : null,
                'addCondition' => $manages ? "{$base}/conditions" : null,
                'vault' => $guard->basisOf($viewer, $person->id, Scope::VaultAll) !== null ? "{$base}/vault" : null,
                'sharing' => $manages ? "{$base}/sharing" : null,
                'consents' => $manages ? "{$base}/consents" : null,
                // PA-92 (decision 38): a dependant at the age, for a manager of the family.
                'ownAccount' => $basis === PersonBasis::FamilyManager && $person->birth_date !== null && $age->hasOwnAccountAge($person->birth_date) ? "{$base}/own-account" : null,
                'corrections' => $manages ? "/app/account/data-rights?person={$person->id}" : null,
                'back' => $membership === null ? '/app/caregivers' : '/app/family',
            ],
        ]);
    }

    public function update(ProfileRequest $request, UpdateProfile $update): RedirectResponse
    {
        $update->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->fields(), ETag::sent($request), $request->versions(), $request->declared(), ShownLocale::of($request), $request->seenBy());

        return back(303);
    }

    public function saveIdentity(IdentityRequest $request, SaveIdentity $save): RedirectResponse
    {
        $save->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->identity());

        return back(303);
    }

    /** "Show" (decision 7): the whole NID, never a page prop; reading another person's writes an access log row. */
    public function showIdentity(Request $request, AccessLogger $accessLog): JsonResponse
    {
        $person = BindPerson::person($request);
        $identity = PersonIdentity::query()->where('person_id', $person->id)->first();
        $basis = BindPerson::basis($request);
        if ($identity?->nid_number_enc !== null && $basis !== PersonBasis::Own) {
            $accessLog->log($person->id, $identity, PersonAccess::accessBasis($basis));
        }

        return response()->json(['nid' => $identity?->nid_number_enc])->header('Cache-Control', 'no-store');
    }
}
