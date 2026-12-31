<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Web;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Services\Http\Support\PersonOfMenu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The two entries of the patient menu. A menu names no person, so they send on to the chosen one. */
final class ServiceMenuController
{
    public function services(Request $request, PersonOfMenu $chosen): RedirectResponse
    {
        return $this->to($request, $chosen, 'services');
    }

    public function orders(Request $request, PersonOfMenu $chosen): RedirectResponse
    {
        return $this->to($request, $chosen, 'orders');
    }

    private function to(Request $request, PersonOfMenu $chosen, string $page): RedirectResponse
    {
        return redirect()->to("/app/people/{$chosen->idFor($request, AccountPages::user($request))}/{$page}");
    }
}
