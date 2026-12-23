<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Profile\AddAllergy;
use App\Modules\Accounts\Actions\Profile\AddCondition;
use App\Modules\Accounts\Actions\Profile\RemoveAllergy;
use App\Modules\Accounts\Actions\Profile\RemoveCondition;
use App\Modules\Accounts\Actions\Profile\UpdateAllergy;
use App\Modules\Accounts\Actions\Profile\UpdateCondition;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AllergyRequest;
use App\Modules\Accounts\Http\Requests\ConditionRequest;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The allergies and conditions a person keeps on their profile (plan-WP-08 decision 9). Thin: each route is one Action. */
final class HealthRowsController
{
    public function addAllergy(AllergyRequest $request, AddAllergy $add): RedirectResponse
    {
        $add->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->row());

        return back(303);
    }

    public function updateAllergy(AllergyRequest $request, UpdateAllergy $update): RedirectResponse
    {
        $update->handle(AccountPages::user($request), BindPerson::person($request)->id, (string) $request->route('allergy'), $request->row());

        return back(303);
    }

    public function removeAllergy(Request $request, RemoveAllergy $remove): RedirectResponse
    {
        $remove->handle(AccountPages::user($request), BindPerson::person($request)->id, (string) $request->route('allergy'));

        return back(303);
    }

    public function addCondition(ConditionRequest $request, AddCondition $add): RedirectResponse
    {
        $add->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->row());

        return back(303);
    }

    public function updateCondition(ConditionRequest $request, UpdateCondition $update): RedirectResponse
    {
        $update->handle(AccountPages::user($request), BindPerson::person($request)->id, (string) $request->route('condition'), $request->row());

        return back(303);
    }

    public function removeCondition(Request $request, RemoveCondition $remove): RedirectResponse
    {
        $remove->handle(AccountPages::user($request), BindPerson::person($request)->id, (string) $request->route('condition'));

        return back(303);
    }
}
