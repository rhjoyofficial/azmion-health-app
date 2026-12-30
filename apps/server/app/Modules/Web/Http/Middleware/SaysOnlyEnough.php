<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Middleware;

use App\Core\Http\ProblemDetails;
use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One answer for every limit of the contact page (plan-WP-15 decision 32), the one of the address and the one of the phone number, with
 * the same words and the same headers. Whoever types the number of somebody else must not hear that this number has written to us.
 * It stands before the limiter, so that it sees both.
 */
final readonly class SaysOnlyEnough
{
    private const string AGAIN_AFTER_SECONDS = '3600';

    public function __construct(private SettingsService $settings) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() !== Response::HTTP_TOO_MANY_REQUESTS) {
            return $response;
        }
        $hasNumber = PhoneFormat::real($this->settings->string('brand.support_phone')) !== null;
        $answer = ProblemDetails::response($request, Response::HTTP_TOO_MANY_REQUESTS, 'contact_enough', Words::get($hasNumber ? 'support_errors.contact_enough_call' : 'support_errors.contact_enough'));
        $answer->headers->set('Retry-After', self::AGAIN_AFTER_SECONDS);

        return $answer;
    }
}
