<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\SignIn\WebSignIn;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;

/**
 * A write that arrives after the session has ended is not done, and the browser lands on the sign-in page. The person
 * is told there that the last step is missing: a plain "You were signed out" would leave them thinking that it is saved.
 */
final class LostStep
{
    public const string NOTICE = 'signed_out_unsaved';

    /** Routes that change nothing a person could miss. */
    private const array LOSES_NOTHING = ['sign-out', 'session.keepalive'];

    /** Whether this request wanted to change something. */
    public static function in(Request $request): bool
    {
        return ! $request->isMethodSafe() && ! $request->routeIs(...self::LOSES_NOTHING);
    }

    /** The sign-in page of the surface asked for (plan-WP-07 decision 6, R5), with the notice when a step was lost. */
    public static function guestsTo(Request $request): string
    {
        if ($request->hasSession() && (self::in($request) || self::cameBackExpired($request))) {
            $request->session()->flash(WebSignIn::NOTICE, self::NOTICE);
        }

        return match (true) {
            $request->is('console', 'console/*') => '/console/sign-in',
            $request->is('admin', 'admin/*', 'hw', 'hw/*') => '/admin/sign-in',
            default => '/app/sign-in',
        };
    }

    /** The page was open too long (419, ErrorPages) and its way back ends here: the toast would be lost on the way. */
    private static function cameBackExpired(Request $request): bool
    {
        $errors = $request->session()->get('errors');

        // Not has(): the key has no words, and has() then says no.
        return $errors instanceof ViewErrorBag && in_array('expired', $errors->getBag('default')->keys(), true);
    }
}
