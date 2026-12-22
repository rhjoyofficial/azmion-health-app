<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Ui\UiPreferences;
use App\Modules\Accounts\Actions\Profile\SavePreferences;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\PreferencesRequest;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The display choices of an account (plan-WP-08 decision 10): the patient's tab, and the save of every web surface. */
final class PreferencesController
{
    private const int ONE_YEAR_MINUTES = 60 * 24 * 365;

    public function show(Request $request): Response
    {
        return AccountPages::render('preferences', [
            'tabs' => AccountPages::tabs(BindPerson::person($request)),
            'actions' => ['save' => '/app/account/preferences'],
        ]);
    }

    /**
     * A cookie beats the saved choice (it is this device's own switch), so this browser gets the new values as cookies
     * too: without that, an old cookie would hide what was just saved. Low data and large text stay readable by script,
     * for the page's own switches write them.
     */
    public function save(PreferencesRequest $request, SavePreferences $save): RedirectResponse
    {
        $choices = $request->choices();
        $save->handle(AccountPages::user($request), $choices);

        $answer = back(303);
        if (isset($choices['locale'])) {
            $answer->withCookie(cookie(UiPreferences::LOCALE_COOKIE, $choices['locale'], self::ONE_YEAR_MINUTES));
        }
        foreach (['large_text' => UiPreferences::LARGE_TEXT_COOKIE, 'low_data_mode' => UiPreferences::LOW_DATA_COOKIE] as $field => $cookie) {
            if (isset($choices[$field])) {
                $answer->withCookie(cookie($cookie, $choices[$field] ? '1' : '0', self::ONE_YEAR_MINUTES, httpOnly: false));
            }
        }

        return $answer;
    }
}
