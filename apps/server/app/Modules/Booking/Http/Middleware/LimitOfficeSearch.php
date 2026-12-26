<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Middleware;

use App\Modules\Booking\Support\OfficeSearch;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * A search in the office list looks up a patient, so it counts against `patient_lookup`, in one count with the patient look-up of
 * the admin panel (plan-WP-08 decision 41): else the list would be the way around that limit. The day list and the call list, which
 * have the same address and no search word, are not counted. "Load more" of a search is a search again. Stands after `can:`, so
 * a login that may not look is refused as such and counts nothing.
 */
final class LimitOfficeSearch
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $request->headers->has(OfficeSearch::HEADER) ? $this->throttle->handle($request, $next, 'patient_lookup') : $next($request);
    }
}
