<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Ui\RequestLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the language of the request (plan-WP-06 decision 17, R1, R14): the `locale` cookie, else the
 * surface default setting, among the enabled languages only. Runs right after the session is there and before anything that can
 * refuse (bootstrap/app.php, the priority list): a used-up limit or a sign-in that is needed has words too.
 */
final class SetLocale
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        RequestLocale::set($request);

        return $next($request);
    }
}
