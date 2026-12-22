<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Http\Requests\FamilyNameRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\FamilyLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The family routes of the patient app (spec/05 M02, plan-WP-08 decisions 11, 14 and 16). */
final class FamiliesController
{
    /** @return Paginated<array<string, mixed>> */
    public function mine(Request $request, FamilyLists $lists): Paginated
    {
        return $lists->forApi(AccountPages::user($request), ListQuery::from($request));
    }

    public function store(FamilyNameRequest $request, CreateFamilyGroup $create): JsonResponse
    {
        $group = $create->handle(AccountPages::user($request), $request->groupName());

        return response()->json(['id' => $group->id, 'name' => $group->name, 'max_members' => $group->max_members_snapshot], 201);
    }
}
