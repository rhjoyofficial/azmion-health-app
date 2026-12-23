<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\UiPreferences;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * GET / (home): to the website in the visitor's language, the `locale` cookie when it names an enabled language, else
 * lang.patient_default (plan-WP-10 decision 4). Never stored: the answer depends on a cookie. The address is the
 * configured public one, never the host of the request (decision 9).
 */
final class RootRedirectController
{
    public function __invoke(Request $request): RedirectResponse
    {
        return new RedirectResponse(SiteUrl::full('site.home', UiPreferences::for($request)->locale()), 302, ['Cache-Control' => 'no-store']);
    }
}
