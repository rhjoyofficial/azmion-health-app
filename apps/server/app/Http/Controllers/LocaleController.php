<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Ui\UiPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The language toggle (plan-WP-06 decision 17): POST /locale with an enabled language sets the
 * `locale` cookie for a year and goes back. Saving the choice into users.locale (with its audit row)
 * is WP-08; until then the cookie is the choice.
 */
final class LocaleController extends Controller
{
    private const int ONE_YEAR_MINUTES = 60 * 24 * 365;

    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in(UiPreferences::for($request)->locales())],
        ]);

        return back()->withCookie(cookie(UiPreferences::LOCALE_COOKIE, (string) $validated['locale'], self::ONE_YEAR_MINUTES));
    }
}
