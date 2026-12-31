<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Web;

use App\Modules\Accounts\Http\Support\AccountPages;
use App\Modules\Foundation\Http\Support\AuthPages;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Services\Actions\SendToPharmacy;
use App\Modules\Services\Http\Requests\PharmacyRequest;
use App\Modules\Services\Http\Support\PharmacyPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** Sending medicines of a prescription to a pharmacy (PA-62). The address names the paper and no person, as the page of the paper does. */
final class PharmacyController
{
    public function show(Request $request, string $prescription, PharmacyPage $page): Response
    {
        return AuthPages::render('patient/services/pharmacy', $page->props(AccountPages::user($request), $prescription, $request));
    }

    public function store(PharmacyRequest $request, string $prescription, SendToPharmacy $send): RedirectResponse
    {
        $order = $send->handle(AccountPages::user($request), $prescription, $request->order());

        return redirect(PayAddress::orderPage($order->person_id, $order->id), 303);
    }
}
