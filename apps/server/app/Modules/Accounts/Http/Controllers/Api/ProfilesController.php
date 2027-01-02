<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\RestoreDependant;
use App\Modules\Accounts\Actions\Profile\UpdateProfile;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\DependantRequest;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use App\Modules\Accounts\Http\Requests\RemoveDependantRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Http\Resources\PersonResource;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The app's profile rows of spec/05 M02 (`/me`, `/me/profile`, `/profiles`, `/profiles/{id}`): ETAG on the two PATCHes. */
final class ProfilesController
{
    public function me(Request $request, PersonResource $resource, PermissionSet $permissions): JsonResponse
    {
        $user = AccountPages::user($request);
        $person = BindPerson::person($request);

        return $this->answer($person, [
            'id' => $user->id,
            'account_kind' => $user->account_kind,
            'roles' => $permissions->rolesFor($user),
            'profile' => $resource->forApi($user, $person),
        ]);
    }

    /** @return Paginated<array{id: string, name: string, basis: string, scopes: list<string>}> */
    public function index(Request $request, PeopleLists $lists): Paginated
    {
        return $lists->people(AccountPages::user($request), ListQuery::from($request));
    }

    public function show(Request $request, PersonResource $resource): JsonResponse
    {
        $person = BindPerson::person($request);

        return $this->answer($person, $resource->forApi(AccountPages::user($request), $person));
    }

    public function update(ProfileRequest $request, UpdateProfile $update, PersonResource $resource): JsonResponse
    {
        $user = AccountPages::user($request);
        $person = BindPerson::person($request);
        $update->handle($user, $person->id, $request->fields(), ETag::sent($request), $request->versions(), $request->declared(), ShownLocale::of($request), $request->seenBy());

        return $this->answer($person->refresh(), $resource->forApi($user, $person));
    }

    /** Adds a dependant (decision 13): to `family_id`, or without one to a first group made with them (decision 11). */
    public function store(DependantRequest $request, AddDependant $add, PersonResource $resource): JsonResponse
    {
        $user = AccountPages::user($request);
        $groupId = $request->input('family_id');
        $added = $add->handle($user, is_string($groupId) ? strtolower($groupId) : null, $request->fields(), $request->relationship(),
            $request->ticks(), $request->versions(), $request->declared(), ShownLocale::of($request), seenBy: $request->seenBy());

        return $this->answer($added['person']->refresh(), [...$resource->forApi($user, $added['person']), 'family_id' => $added['groupId']])->setStatusCode(201);
    }

    /** Removes a dependant (decision 13); own and cared-for people answer 404. */
    public function destroy(RemoveDependantRequest $request, RemoveDependant $remove): Response
    {
        $remove->handle(AccountPages::user($request), null, BindPerson::person($request)->id, $request->reason());

        return response()->noContent();
    }

    /** Undoes a removal inside the restore window (decision 49). */
    public function restore(Request $request, RestoreDependant $restore): JsonResponse
    {
        $person = $restore->handle(AccountPages::user($request), null, strtolower((string) $request->route('dependant')));

        return $this->answer($person->refresh(), ['id' => $person->id, 'name' => $person->display_name]);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(Person $person, array $body): JsonResponse
    {
        return response()->json($body)->header('ETag', ETag::forModel($person))->header('Cache-Control', 'no-store');
    }
}
