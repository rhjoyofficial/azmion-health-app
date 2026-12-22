<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ETag;
use App\Modules\Accounts\Actions\Access\SetSharing;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\SharingRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\SharingLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The app's `/profiles/{id}/sharing` (spec/05 M02, plan-WP-08 decisions 8 and 17): the PUT needs If-Match. */
final class SharingController
{
    public function show(Request $request, SharingLists $lists): JsonResponse
    {
        return self::answer(BindPerson::person($request), $lists);
    }

    public function update(SharingRequest $request, SetSharing $set, SharingLists $lists): JsonResponse
    {
        $person = BindPerson::person($request);
        $set->handle(AccountPages::user($request), $person->id, $request->grants(), ETag::sent($request));

        return self::answer($person, $lists);
    }

    private static function answer(Person $person, SharingLists $lists): JsonResponse
    {
        $page = $lists->forPage($person);

        return response()->json($lists->forApi($person, $page))->header('ETag', $page['version'])->header('Cache-Control', 'no-store');
    }
}
