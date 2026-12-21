<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every error the framework itself raises for an /api/v1 caller answers as an RFC 9457 problem (spec/05 1.4;
 * verifier round 2, N7): a missing ability or permission, a record or address that is not there, a method the address
 * does not take, a plain validate() call, a framework throttle, and any unexpected error. Registered as the render
 * callback in bootstrap/app.php; it runs after the framework has turned its own exceptions into HTTP ones
 * (a model not found is a 404, a denied ability a 403).
 *
 * The status code is the one the framework chose; the `code` and the words come from this table alone. The message
 * of the exception is never shown: it can name a class, a table or an id. With `app.debug` on (a developer PC) a 5xx
 * answer also carries a `debug` member with the cause; a trace is never sent (it is in the log).
 *
 * Left to others, on purpose:
 * - any address outside /api (web pages keep Laravel's JSON and the Inertia error pages);
 * - a refusal that already carries its answer (an exception with its own render(), an HttpResponseException such as
 *   ProblemValidation and the named limiters of RateLimits throw);
 * - a refused or missing token (AuthenticationException): Foundation's renderer answers 401 `token_expired` or
 *   `token_revoked`, and it is registered after this one.
 */
final class ApiProblems
{
    /** The code of a status; any other 4xx is `request_refused`, any other 5xx `server_error`. */
    private const array CODES = [
        400 => 'bad_request',
        401 => 'token_revoked',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        413 => 'payload_too_large',
        503 => 'service_unavailable',
    ];

    /** The answer for this error, or null when the framework (or a later renderer) should answer. */
    public static function render(Throwable $e, Request $request): ?Response
    {
        if (! $request->is('api/*') || $e instanceof HttpResponseException || $e instanceof AuthenticationException) {
            return null;
        }
        if ($e instanceof ValidationException) {
            return $e->response === null ? ProblemDetails::validationFailed($request, $e->errors(), $e->status) : null;
        }

        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];
        if ($status < 400 || $status > 599) {
            $status = 500;
        }
        if ($status === 429) {
            return RateLimits::tooMany($request, $headers);
        }

        $code = self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'request_refused');

        return ProblemDetails::response($request, $status, $code, ProblemDetails::title($code), extensions: self::debug($e, $status))
            ->withHeaders($headers);
    }

    /**
     * The cause of a 5xx for the developer, only with `app.debug` on. No trace, and never on a 4xx (a refusal says
     * the same thing to everyone).
     *
     * @return array<string, mixed>
     */
    private static function debug(Throwable $e, int $status): array
    {
        if ($status < 500 || config('app.debug') !== true) {
            return [];
        }

        return ['debug' => [
            'exception' => $e::class,
            // A database message can hold bytes that are not UTF-8, which JSON cannot carry.
            'message' => mb_scrub($e->getMessage(), 'UTF-8'),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]];
    }
}
