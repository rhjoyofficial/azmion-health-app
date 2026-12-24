<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\PersonPicker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** POST /app/people/{person}/pick (plan-WP-08 decision 2): whose records the pages show; it opens nothing. */
final class PickPersonController
{
    public function __invoke(Request $request, PersonPicker $picker): RedirectResponse
    {
        $picker->pick($request, BindPerson::person($request), BindPerson::basis($request));

        return back(303);
    }
}
