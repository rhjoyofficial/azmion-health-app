<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\SettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The 14 named rate limiters of spec/03 8.3 (plan-WP-07 decision 29, R3, R18), each read from its `rate_limits.*`
 * setting at every request through SettingsService, so an admin change applies at once. Routes use them as
 * `throttle:<name>`; `RateLimits::register()` must have run (a provider's boot), or Laravel refuses the route.
 *
 * Keys: the user id when signed in, else the IP; except
 * - otp_send: per IP and per device (`X-Device-Id`, hashed), counted once per request by the route; the per-phone part
 *   is counted inside RequestCode with hitPhone(), because the phone is known only after validation and Laravel runs
 *   `throttle` before any other middleware (repo CLAUDE.md trap);
 * - otp_verify: phone hash + IP on every path (R3: never by account), the phone read from the form or the session;
 * - pin_verify, second_step, two_factor: per account (the user when signed in, else the sign-in ticket of the guest);
 * - ai_helper: per hour and per day; hw_lookup: per health worker here, per phone in the lookup Action (hitPhone).
 * Over the limit: 429 problem+json `too_many_attempts` with `Retry-After` and `retry_after_seconds` (spec/05 1.4).
 * Keys never hold a phone number, a device id or a ticket in plain text.
 */
final class RateLimits
{
    public const array LIMITERS = RateLimitShape::LIMITERS;

    /** Where the web sign-in keeps the phone hash (hex) between the code request and the verify step. */
    public const string SESSION_PHONE_HASH = 'sign_in.phone_hash';

    /** Where the web sign-in keeps the current ticket of a guest (the API sends it as `ticket`). */
    public const string SESSION_TICKET = 'sign_in.ticket';

    public static function register(): void
    {
        foreach (self::LIMITERS as $name) {
            RateLimiter::for($name, fn (Request $request): array => self::limitsFor($name, $request));
        }
    }

    /** @return list<Limit> */
    public static function limitsFor(string $name, Request $request): array
    {
        $value = app(SettingsService::class)->json("rate_limits.{$name}");

        $limits = match ($name) {
            'otp_send' => array_filter([
                self::pair($value['per_ip'] ?? null, 'ip:'.self::ip($request)),
                self::deviceKey($request) === null ? null : self::pair($value['per_device'] ?? null, 'device:'.self::deviceKey($request)),
            ]),
            'otp_verify' => [self::pair($value, 'phone:'.self::phoneKey($request).'|ip:'.self::ip($request))],
            'pin_verify', 'second_step', 'two_factor' => [self::pair($value, self::accountKey($request))],
            'ai_helper' => [
                self::count($value['hour'] ?? null, 60, 'hour:'.self::callerKey($request)),
                self::count($value['day'] ?? null, 1440, 'day:'.self::callerKey($request)),
            ],
            'hw_lookup' => [self::pair($value['per_user'] ?? null, self::callerKey($request))],
            default => [self::pair($value, self::callerKey($request))],
        };

        return array_values(array_filter($limits));
    }

    /**
     * The phone part of a limiter (`otp_send.per_phone`, `hw_lookup.per_phone`), counted by the Action that knows the
     * phone, on every request: null when the request may go on (and it was counted), else the seconds to wait.
     */
    public static function hitPhone(string $limiter, string $part, string $phoneHash): ?int
    {
        $value = app(SettingsService::class)->json("rate_limits.{$limiter}");
        [$count, $minutes] = self::countAndMinutes($value[$part] ?? null);
        $key = "{$limiter}:{$part}:".bin2hex($phoneHash);

        if (RateLimiter::tooManyAttempts($key, $count)) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, $minutes * 60);

        return null;
    }

    /** @param  array<string, string>  $headers  Laravel's Retry-After and X-RateLimit-* headers */
    public static function tooMany(Request $request, array $headers): Response
    {
        $seconds = max(1, (int) ($headers['Retry-After'] ?? 60));
        $text = __('auth_errors.too_many_attempts');
        $title = str_replace('{m}', (string) max(1, intdiv($seconds + 59, 60)), is_string($text) ? $text : 'too_many_attempts');

        return ProblemDetails::response($request, 429, 'too_many_attempts', $title, extensions: ['retry_after_seconds' => $seconds])
            ->withHeaders($headers);
    }

    private static function pair(mixed $value, string $key): ?Limit
    {
        if ($value === null) {
            return null;
        }
        [$count, $minutes] = self::countAndMinutes($value);

        return self::limit(Limit::perMinutes($minutes, $count), $key);
    }

    private static function count(mixed $count, int $minutes, string $key): ?Limit
    {
        return is_int($count) ? self::limit(Limit::perMinutes($minutes, $count), $key) : null;
    }

    private static function limit(Limit $limit, string $key): Limit
    {
        return $limit->by($key)->response(fn (Request $request, array $headers): Response => self::tooMany($request, $headers));
    }

    /** @return array{int, int} [count, minutes]; a malformed value fails closed to one try per minute. */
    private static function countAndMinutes(mixed $value): array
    {
        if (is_array($value) && array_is_list($value) && count($value) === 2 && is_int($value[0]) && is_int($value[1])) {
            return [max(1, $value[0]), max(1, $value[1])];
        }

        return [1, 1];
    }

    private static function ip(Request $request): string
    {
        return (string) $request->ip();
    }

    /** Signed in: the user; a guest: the IP. */
    private static function callerKey(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? 'user:'.$id : 'ip:'.self::ip($request);
    }

    /** Per account: the user when signed in, else the guest's sign-in ticket (hashed), else the IP. */
    private static function accountKey(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();
        if (is_string($id) || is_int($id)) {
            return 'user:'.$id;
        }

        $ticket = $request->input('ticket');
        if (! is_string($ticket) || $ticket === '') {
            $ticket = $request->hasSession() ? $request->session()->get(self::SESSION_TICKET) : null;
        }

        return is_string($ticket) && $ticket !== '' ? 'ticket:'.hash('sha256', $ticket) : 'ip:'.self::ip($request);
    }

    private static function deviceKey(Request $request): ?string
    {
        $device = $request->header('X-Device-Id');

        return is_string($device) && $device !== '' ? hash('sha256', $device) : null;
    }

    /** The phone's blind index (hex) from the form, else from the web session, else "none". */
    private static function phoneKey(Request $request): string
    {
        $phone = $request->input('phone');
        $e164 = is_string($phone) ? BdPhone::tryParse($phone) : null;
        if ($e164 !== null) {
            return bin2hex(BlindIndex::of(BlindIndex::PHONE, $e164));
        }

        $stored = $request->hasSession() ? $request->session()->get(self::SESSION_PHONE_HASH) : null;

        return is_string($stored) && preg_match('/^[0-9a-f]{64}$/', $stored) === 1 ? $stored : 'none';
    }
}
