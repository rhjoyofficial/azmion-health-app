<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Actions\Access\UnhideItem;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\HideItemRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\HiddenItemLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The app's twins of the hidden items (plan-WP-08 decisions 18 and 40); GET `/profiles/{id}/sharing` lists them. */
final class HiddenItemsController
{
    public function store(HideItemRequest $request, HideItem $hide, HiddenItemLists $lists): JsonResponse
    {
        $rule = $hide->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->itemType(), $request->itemId(), $request->hiddenFrom());

        return response()->json(HiddenItemLists::forApi($lists->rows([$rule]))[0], $rule->wasRecentlyCreated ? 201 : 200)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, UnhideItem $unhide): Response
    {
        $unhide->handle(AccountPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('rule')));

        return response()->noContent();
    }
}
