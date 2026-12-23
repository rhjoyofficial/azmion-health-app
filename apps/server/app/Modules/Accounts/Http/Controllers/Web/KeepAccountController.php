<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Keep your account?": the sign-in gate of a switched-off account on the website (plan-WP-08 decision 51). Part F1 fills
 * it; until then nobody passes: every visit goes back to the sign-in page.
 */
final class KeepAccountController
{
    public function show(Request $request): RedirectResponse
    {
        return AuthPages::restart($request, Surface::PatientWeb);
    }

    public function submit(Request $request): RedirectResponse
    {
        return AuthPages::restart($request, Surface::PatientWeb);
    }
}
