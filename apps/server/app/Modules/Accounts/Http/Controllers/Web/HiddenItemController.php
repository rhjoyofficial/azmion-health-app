<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Actions\Access\UnhideItem;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\HideItemRequest;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Hidden items (plan-WP-08 decision 18): the item's own screen hides, the sharing page shows again; both go back there. */
final class HiddenItemController
{
    public function store(HideItemRequest $request, HideItem $hide): RedirectResponse
    {
        $hide->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->itemType(), $request->itemId(), $request->hiddenFrom());

        return back(303);
    }

    public function destroy(Request $request, UnhideItem $unhide): RedirectResponse
    {
        $unhide->handle(AccountPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('rule')));

        return back(303);
    }
}
