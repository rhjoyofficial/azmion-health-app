<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The language of a web request (UiPreferences: the cookie, the person's own choice, the default of the surface). Whoever writes
 * words before SetLocale has run asks for it here first: an error before the route, a limit of a route without a session.
 *
 * With the database away the person's own choice is not known; the cookie and the built-in default still are, so there is always a
 * language. An address under /api has its language from the start (SetApiLocale).
 */
final class RequestLocale
{
    /** False when only the request itself could be asked. */
    public static function set(Request $request): bool
    {
        if ($request->is('api/*')) {
            return true;
        }

        try {
            app()->setLocale(UiPreferences::for($request)->locale());

            return true;
        } catch (Throwable $thrown) {
            Log::warning('ui: the language of the person could not be read, the request alone says it', ['exception' => $thrown]);
            app()->setLocale(UiPreferences::fromRequestAlone($request)->locale());

            return false;
        }
    }
}
