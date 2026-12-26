<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Http\Idempotency\Claim;
use App\Core\Http\Idempotency\ClaimOutcome;
use App\Core\Http\Idempotency\IdempotencyKeys;
use App\Core\Http\ProblemDetails;
use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Support\MessageBag;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `Idempotency-Key` on the routes marked IDEM (spec/05 section 1.6). Put it AFTER the auth middleware:
 *
 *   Route::post('/bookings', ...)->middleware(['auth:sanctum', Idempotency::class]);
 *
 * Same key + same request (method, path, query, body) = the first answer again, with `Idempotent-Replayed: true`.
 * Same key + another request = 409 idempotency_key_reused. Same key while the first is running = 409
 * idempotency_request_in_progress. Only an answer below 400 is kept: an error (4xx, 5xx, exception) releases the
 * key, so a corrected or later retry runs again instead of replaying a refusal such as "step-up required".
 * A web form that is refused is sent back with a redirect and the words in the session: that is an error too.
 * Keys live for the setting api.idempotency_hours, measured on the Clock. For JSON routes: a non-JSON body is
 * not kept (the status is). The kept answer is encrypted (IdempotencyKeys).
 *
 * CONTRACT for every IDEM route's handler (it is what makes releasing on error safe; spec/05 1.6 says "same key =
 * first response again", we replay only successes):
 *   1. do ALL its writes in ONE database transaction that commits only on success, so an error or exception
 *      leaves nothing behind and the retry does the work exactly once;
 *   2. never return 4xx/5xx, nor flash errors, after that transaction committed (the key would be released and a
 *      retry would write a second time). Work outside the database (a gateway call, a queued job) must be keyed by the
 *      record the transaction wrote, never started before it commits.
 */
final class Idempotency
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    public function __construct(
        private readonly IdempotencyKeys $keys,
        private readonly SettingsService $settings,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $userId = $request->user()?->getAuthIdentifier();
        if (! is_string($userId)) {
            throw new AuthenticationException;
        }

        $key = $request->headers->get(self::HEADER);
        if ($key === null || trim($key) === '') {
            return ProblemDetails::response($request, 400, 'idempotency_key_required',
                'Idempotency-Key header is required', 'Send a new UUID in the Idempotency-Key header and reuse it only to retry this request.');
        }
        if (! Str::isUuid($key)) {
            return ProblemDetails::response($request, 400, 'idempotency_key_invalid',
                'Idempotency-Key header must be a UUID');
        }

        $route = $request->method().' /'.ltrim($request->path(), '/');
        $claim = $this->keys->claim($userId, strtolower($key), $route, self::requestHash($request), $this->keepHours(), $this->lockSeconds());

        return match ($claim->outcome) {
            ClaimOutcome::Run => $this->run($claim, $request, $next),
            ClaimOutcome::Replay => self::replay($claim),
            ClaimOutcome::InProgress => ProblemDetails::response($request, 409, 'idempotency_request_in_progress',
                'This request is still being processed', 'Wait a moment, then retry with the same Idempotency-Key.'),
            ClaimOutcome::Reused => ProblemDetails::response($request, 409, 'idempotency_key_reused',
                'This Idempotency-Key was already used for a different request', 'Send a new Idempotency-Key for a new request.'),
        };
    }

    /**
     * SHA-256 (hex) over method, path, query and body, with object keys sorted, so a retry that orders its JSON
     * keys differently is still the same request.
     */
    public static function requestHash(Request $request): string
    {
        $body = $request->isJson()
            ? $request->json()->all()
            : array_replace_recursive($request->request->all(), $request->allFiles());

        return hash('sha256', implode("\n", [
            $request->method(),
            '/'.ltrim($request->path(), '/'),
            json_encode(self::canonical($request->query->all()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            json_encode(self::canonical($body), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        ]));
    }

    /** @param  Closure(Request): Response  $next */
    private function run(Claim $claim, Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->keys->release($claim);

            throw $e;
        }

        if ($response->getStatusCode() >= 400 || self::isRefusedForm($request, $response)) {
            $this->keys->release($claim);

            return $response;
        }

        $this->keys->complete($claim, $response->getStatusCode(), self::jsonBody($response));

        return $response;
    }

    /**
     * A redirect that carries errors of any bag, or a page problem, flashed by THIS answer. What an earlier answer
     * left in the session is listed under `_flash.old` and says nothing about this one.
     */
    private static function isRefusedForm(Request $request, Response $response): bool
    {
        if (! $response->isRedirection() || ! $request->hasSession()) {
            return false;
        }
        $session = $request->session();
        $flashed = (array) $session->get('_flash.new', []);
        if (in_array(RateLimits::FLASH, $flashed, true)) {
            return true;
        }
        $errors = in_array('errors', $flashed, true) ? $session->get('errors') : null;

        return $errors instanceof ViewErrorBag
            && array_filter($errors->getBags(), fn (MessageBag $bag): bool => $bag->isNotEmpty()) !== [];
    }

    private static function replay(Claim $claim): Response
    {
        $status = $claim->status ?? Response::HTTP_OK;
        // The headers of the first answer are not kept, and what it held may be private: nothing on the way may keep this one.
        $headers = [self::REPLAYED_HEADER => 'true', 'Cache-Control' => 'no-store'];

        return $claim->body === null
            ? new Response('', $status, $headers)
            : new Response($claim->body, $status, ['Content-Type' => 'application/json', ...$headers]);
    }

    private static function jsonBody(Response $response): ?string
    {
        $content = $response->getContent();
        if (! is_string($content) || $content === '' || ! json_validate($content)) {
            return null;
        }

        return $content;
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            $path = $value->getRealPath();

            return 'file:'.($path === false ? '' : (string) hash_file('sha256', $path));
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    private function keepHours(): int
    {
        try {
            return $this->settings->int('api.idempotency_hours');
        } catch (UnknownSetting) {
            // Only before the settings seed has run (a fresh database).
            return self::configInt('core.idempotency.fallback_hours', 24);
        }
    }

    private function lockSeconds(): int
    {
        return self::configInt('core.idempotency.lock_seconds', 120);
    }

    private static function configInt(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_int($value) ? $value : $default;
    }
}
