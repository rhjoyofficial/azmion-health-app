<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Ui\UiPreferences;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * Shares the theme with the views, allow-listed (light, dark or system; default light, plan-WP-06 R23):
     * the raw cookie never reaches the HTML or the inline script.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        View::share('appearance', UiPreferences::for($request)->theme());

        return $next($request);
    }
}
