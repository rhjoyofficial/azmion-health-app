<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Profile\UpdateProfile;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use App\Modules\Accounts\Http\Resources\PersonResource;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $update->handle($user, $person->id, $request->fields(), ETag::sent($request));

        return $this->answer($person->refresh(), $resource->forApi($user, $person));
    }

    /** @param  array<string, mixed>  $body */
    private function answer(Person $person, array $body): JsonResponse
    {
        return response()->json($body)->header('ETag', ETag::forModel($person))->header('Cache-Control', 'no-store');
    }
}
