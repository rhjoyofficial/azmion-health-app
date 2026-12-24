<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Http\Requests\FamilyNameRequest;
use App\Modules\Accounts\Http\Requests\TransferHolderRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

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

    /** One's own row = leave; another adult's = removed by the holder (decision 16). */
    public function removeMember(Request $request, Families $families, LeaveFamily $leave, RemoveFamilyAdult $remove): Response
    {
        $user = AccountPages::user($request);
        [$group, $member] = [strtolower((string) $request->route('group')), strtolower((string) $request->route('member'))];
        $families->isOwnRow($user, $group, $member) ? $leave->handle($user, $group) : $remove->handle($user, $group, $member);

        return response()->noContent();
    }

    public function transfer(TransferHolderRequest $request, TransferHolder $transfer): JsonResponse
    {
        $group = $transfer->handle(AccountPages::user($request), strtolower((string) $request->route('group')), $request->memberId());

        return response()->json(['id' => $group->id, 'holder_member_id' => $group->holder_member_id]);
    }
}
