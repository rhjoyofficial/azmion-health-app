<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\SettingsService;
use App\Core\Ui\RequestLocale;
use App\Core\Ui\Words;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The 14 named rate limiters of spec/03 8.3 (plan-WP-07 decision 29, R3, R18), `media` (plan-WP-09 decision 28), `site` and
 * `site_search` (plan-WP-10 decision 10), `site_video` (its decision 24a) and the three `video_*` of plan-WP-23, each read from its `rate_limits.*`
 * setting at every request through SettingsService, so an admin change applies at once. Routes use them as
 * `throttle:<name>`; `RateLimits::register()` must have run (a provider's boot), or Laravel refuses the route.
 *
 * Keys: the user id when signed in, else the IP; except
 * - otp_send: per IP and per device (`X-Device-Id`, hashed), counted once per request by the route; the per-phone part
 *   is counted inside RequestCode with hitPhone(), because the phone is known only after validation and Laravel runs
 *   `throttle` before any other middleware (repo CLAUDE.md trap);
 * - otp_verify: per phone hash AND per IP, two counts (R3: never by account; B-A4). With a web sign-in in progress the
 *   phone is the session's, and a form phone that differs is refused 422 `phone_invalid`, so a new number in the form
 *   never starts a fresh count; without a session (the API) the phone is the form's, and the IP count still holds;
 * - pin_verify, second_step, two_factor: per account. Signed in: the user. A guest at the second step: the ticket the
 *   handler uses (currentTicket(): the session's on the web, ignoring any form ticket; the `ticket` input only on a
 *   stateless API request, and only in the issued format) AND the IP, so a new ticket never resets the count (B-A3);
 * - media, site, site_search, site_video: the IP only, never the user (see limitsFor()). site_search counts a request that carries
 *   search text and no other;
 * - ai_helper: per hour and per day; hw_lookup: per health worker here, per phone in the lookup Action (hitPhone).
 * The per-IP count of otp_send, otp_verify, pin_verify, second_step and two_factor is the setting's own `per_ip` member,
 * never the per-phone or per-account number (B-A5: carrier NAT puts many people behind one address); a value without
 * it counts DEFAULT_PER_IP. A pair value (the spec shape) is read as the per-phone or per-account part.
 * Over the limit: 429 problem+json `too_many_attempts` with `Retry-After` and `retry_after_seconds` (spec/05 1.4);
 * `site` and `site_search` answer a visitor instead (tooManyOnSite(), plan-WP-10 decision 41).
 * Keys never hold a phone number, a device id or a ticket in plain text.
 */
final class RateLimits
{
    public const array LIMITERS = RateLimitShape::LIMITERS;

    /** Where the web sign-in keeps the phone hash (hex) between the code request and the verify step. */
    public const string SESSION_PHONE_HASH = 'sign_in.phone_hash';

    /** Where the web sign-in keeps the current ticket of a guest (the API sends it as `ticket`). */
    public const string SESSION_TICKET = 'sign_in.ticket';

    /** An issued ticket: 32 random bytes as base64url (IssueTicket). */
    public const string TICKET_FORMAT = '/^[A-Za-z0-9_-]{43}$/';

    /** The per-IP count when a sign-in limiter's value has no `per_ip` (B-A5; the figure of owner decision O2). */
    public const array DEFAULT_PER_IP = [60, 60];

    /** The flash key of a refused sign-in step on Inertia pages (the same as Foundation's CodeProblem::FLASH). */
    public const string FLASH = 'auth_problem';

    public static function register(): void
    {
        foreach (self::LIMITERS as $name) {
            RateLimiter::for($name, fn (Request $request): array => self::limitsFor($name, $request));
        }
    }

    /** @return list<Limit> */
    public static function limitsFor(string $name, Request $request): array
    {
        $value = self::setting($name);

        $limits = match ($name) {
            'otp_send' => array_filter([
                // otp_send is always an object (per_phone, per_device, per_ip); any other shape fails closed.
                self::pair(is_array($value) && ! array_is_list($value) ? self::perIp($value) : null, 'ip:'.self::ip($request)),
                self::deviceKey($request) === null ? null : self::pair($value['per_device'] ?? null, 'device:'.self::deviceKey($request)),
            ]),
            'otp_verify' => [
                ($phone = self::phoneKey($request)) === null ? null : self::pair(self::part($value, 'per_phone'), 'phone:'.$phone),
                self::pair(self::perIp($value), 'ip:'.self::ip($request)),
            ],
            'pin_verify', 'second_step', 'two_factor', 'call_code' => self::accountLimits($value, $request),
            'ai_helper' => [
                self::count($value['hour'] ?? null, 60, 'hour:'.self::callerKey($request)),
                self::count($value['day'] ?? null, 1440, 'day:'.self::callerKey($request)),
            ],
            'hw_lookup' => [self::pair($value['per_user'] ?? null, self::callerKey($request))],
            // By IP only (plan-WP-09 decision 28, plan-WP-10 decisions 10 and 24a): the key never asks for the user, which would wake
            // the session guard and its remember-me cookie on a picture or website route that has no session. The doctor sign-up is
            // the same (plan-WP-11 decision 5), and so is the contact page: somebody signed in elsewhere must not get a second count of their own.
            // The call server has no login (plan-WP-16).
            'media', 'site_video', 'doctor_registration', 'contact', 'webhook_calls' => [self::pair($value, 'ip:'.self::ip($request))],
            'site' => [self::sitePair($value, $request)],
            'site_search' => self::hasSearchText($request) ? [self::sitePair($value, $request)] : [],
            default => [self::pair($value, self::callerKey($request))],
        };

        return array_values(array_filter($limits));
    }

    /**
     * The phone part of a limiter (`otp_send.per_phone`, `otp_number_day.per_phone`, `hw_lookup.per_phone`), counted by the Action that knows the
     * phone, on every request: null when the request may go on (and it was counted), else the seconds to wait.
     *
     * $own: a request that proved who asks is counted for itself and not for the number (plan-WP-15 decision 6), so whoever
     * types a number that is not theirs does not use up the count of its owner, and the other way round.
     */
    public static function hitPhone(string $limiter, string $part, string $phoneHash, ?string $own = null): ?int
    {
        return self::hitPart($limiter, $part, bin2hex($phoneHash).($own === null ? '' : ":{$own}"));
    }

    /** One part of a limiter for a key of the caller, who knows more than the address: null, and it was counted, else the seconds to wait. */
    public static function hitPart(string $limiter, string $part, string $of): ?int
    {
        $value = self::setting($limiter);
        [$count, $minutes] = self::countAndMinutes($value[$part] ?? null);
        $key = "{$limiter}:{$part}:{$of}";

        // Count first, then compare: of two requests of the same moment only one can be the last that is allowed.
        return RateLimiter::hit($key, $minutes * 60) > $count ? max(1, RateLimiter::availableIn($key)) : null;
    }

    /** Takes the last hitPart() back, for a limit that counts wrong tries only. */
    public static function giveBack(string $limiter, string $part, string $of): void
    {
        $key = "{$limiter}:{$part}:{$of}";
        if (RateLimiter::attempts($key) > 0) {
            $value = self::setting($limiter);
            RateLimiter::decrement($key, self::countAndMinutes($value[$part] ?? null)[1] * 60);
        }
    }

    /**
     * A limiter that counts only what turned out wrong, for the class that finds it out: may this login, from this address, try once more?
     *
     * @return int|null the seconds to wait; null: go on
     */
    public static function waitAfterWrong(string $limiter, Request $request, string $userId): ?int
    {
        foreach (self::wrongPairs($limiter, $request, $userId) as $key => [$count]) {
            if (RateLimiter::tooManyAttempts($key, $count)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return null;
    }

    /** One more was wrong: counted for the login and for the address. */
    public static function hitWrong(string $limiter, Request $request, string $userId): void
    {
        foreach (self::wrongPairs($limiter, $request, $userId) as $key => [, $minutes]) {
            RateLimiter::hit($key, $minutes * 60);
        }
    }

    /** @return array<string, array{0: int, 1: int}> */
    private static function wrongPairs(string $limiter, Request $request, string $userId): array
    {
        $value = self::setting($limiter);

        return ["{$limiter}:wrong:user:{$userId}" => self::countAndMinutes(self::part($value, 'per_account')), "{$limiter}:wrong:ip:".self::ip($request) => self::countAndMinutes(self::perIp($value))];
    }

    /**
     * The [count, minutes] of a limiter for one phone, for a caller that counts its own rows (InvitationTexts).
     *
     * @return array{0: int, 1: int}
     */
    public static function phonePair(string $limiter): array
    {
        return self::countAndMinutes(self::part(self::setting($limiter), 'per_phone'));
    }

    /** @param  array<array-key, mixed>  $headers  Laravel's Retry-After and X-RateLimit-* headers (text or whole numbers) */
    public static function tooMany(Request $request, array $headers): Response
    {
        // A picture has no session and no SetLocale.
        RequestLocale::set($request);
        $seconds = self::secondsToWait($headers);

        return ProblemDetails::response($request, 429, 'too_many_attempts', self::waitText($seconds), extensions: ['retry_after_seconds' => $seconds])
            ->withHeaders($headers);
    }

    /**
     * The answer of `site` and `site_search` (plan-WP-10 decision 41): a visitor behind a busy address reads a page, not
     * JSON. A call that asks for JSON keeps the problem answer. On a website page the framework's own exception goes on
     * to ErrorPages, which renders the website's error page; `/` and the feeds have no page to show and answer in plain
     * text, in the visitor's language. The same headers in all three.
     *
     * @param  array<array-key, mixed>  $headers  Laravel's Retry-After and X-RateLimit-* headers (text or whole numbers)
     *
     * @throws ThrottleRequestsException on a website page
     */
    public static function tooManyOnSite(Request $request, array $headers): Response
    {
        if ($request->expectsJson()) {
            return self::tooMany($request, $headers);
        }
        if (SiteRequest::isPage($request)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
        }

        RequestLocale::set($request);

        return (new PlainResponse(self::waitText(self::secondsToWait($headers))."\n", 429, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']))
            ->withHeaders($headers);
    }

    /** @param  array<array-key, mixed>  $headers */
    private static function secondsToWait(array $headers): int
    {
        $retry = $headers['Retry-After'] ?? null;

        return max(1, is_numeric($retry) ? (int) $retry : 60);
    }

    private static function waitText(int $seconds): string
    {
        return Words::get('auth_errors.too_many_attempts', ['m' => max(1, intdiv($seconds + 59, 60))]);
    }

    /** A pair counted by IP, answered by tooManyOnSite(). */
    private static function sitePair(mixed $value, Request $request): Limit
    {
        return self::pair($value, 'ip:'.self::ip($request))
            ->response(fn (Request $refused, array $headers): Response => self::tooManyOnSite($refused, $headers));
    }

    /** Search text as it was sent, before any validation, so a search that is refused later is counted too. */
    private static function hasSearchText(Request $request): bool
    {
        // input() too: a GET with a JSON body carries it there, and a Form Request reads it.
        foreach ([$request->query('q'), $request->input('q')] as $text) {
            if (is_array($text) ? $text !== [] : trim((string) $text) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function pair(mixed $value, string $key): Limit
    {
        // A missing or malformed part fails closed (one try per minute), never open (security review finding 4).
        [$count, $minutes] = self::countAndMinutes($value);

        return self::limit(Limit::perMinutes($minutes, $count), $key);
    }

    private static function count(mixed $count, int $minutes, string $key): Limit
    {
        return self::limit(Limit::perMinutes($minutes, is_int($count) ? max(1, $count) : 1), $key);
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

    /**
     * The visitor's address as a count sees it. One phone or home gets a whole IPv6 network (/64), so its addresses count as
     * one; an IPv4 address written in the IPv6 form is that IPv4 address.
     */
    private static function ip(Request $request): string
    {
        $ip = (string) $request->ip();
        $bytes = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);
        if ($bytes === false) {
            return $ip;
        }
        if (str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($bytes, 12));
        }

        return inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** Signed in: the user; a guest: the IP. */
    private static function callerKey(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? 'user:'.$id : 'ip:'.self::ip($request);
    }

    /**
     * The sign-in ticket of a guest, exactly as the handler must use it (B-A3): on a request with a session (the web)
     * only the session's ticket, whatever the form sends; on a stateless request (the API) the `ticket` input, only in
     * the issued format (43 base64url characters). Null when there is none.
     */
    public static function currentTicket(Request $request): ?string
    {
        $ticket = $request->hasSession() ? $request->session()->get(self::SESSION_TICKET) : $request->input('ticket');

        return is_string($ticket) && preg_match(self::TICKET_FORMAT, $ticket) === 1 ? $ticket : null;
    }

    /** The phone hash (raw 32 bytes) of the web sign-in in progress, or null (no session, none kept, or malformed). */
    public static function sessionPhoneHash(Request $request): ?string
    {
        $stored = $request->hasSession() ? $request->session()->get(self::SESSION_PHONE_HASH) : null;
        if (! is_string($stored) || preg_match('/^[0-9a-f]{64}$/', $stored) !== 1) {
            return null;
        }
        $raw = hex2bin($stored);

        return $raw === false ? null : $raw;
    }

    /**
     * Per account: the user when signed in; a guest by the ticket the handler uses and, always, by the IP (B-A3).
     *
     * @return list<Limit|null>
     */
    private static function accountLimits(mixed $value, Request $request): array
    {
        $id = $request->user()?->getAuthIdentifier();
        if (is_string($id) || is_int($id)) {
            return [self::pair(self::part($value, 'per_account'), 'user:'.$id)];
        }

        $ticket = self::currentTicket($request);

        return [
            $ticket === null ? null : self::pair(self::part($value, 'per_account'), 'ticket:'.hash('sha256', $ticket)),
            self::pair(self::perIp($value), 'ip:'.self::ip($request)),
        ];
    }

    /**
     * The per-account [count, minutes] of a sign-in limiter, for code that counts in the database instead of the cache
     * (Foundation's SecondStepLock reads `two_factor`): the `per_account` member, or a pair value itself (B-A5).
     *
     * @return array{int, int}
     */
    public static function accountPair(string $limiter): array
    {
        return self::countAndMinutes(self::part(self::setting($limiter), 'per_account'));
    }

    /**
     * The one typed read of `rate_limits.<limiter>` (security review finding 4). A stored value that is not json reads
     * as null, which every caller turns into one try per minute: a malformed value fails closed, never open.
     */
    private static function setting(string $limiter): mixed
    {
        try {
            return app(SettingsService::class)->json("rate_limits.{$limiter}");
        } catch (LogicException) {
            return null;
        }
    }

    /** The named part of an object value; a pair value (the spec shape) is that part itself. Missing: fails closed. */
    private static function part(mixed $value, string $name): mixed
    {
        if (is_array($value) && ! array_is_list($value)) {
            return $value[$name] ?? [1, 1];
        }

        return $value;
    }

    /** @return mixed the `per_ip` member, else DEFAULT_PER_IP (B-A5) */
    private static function perIp(mixed $value): mixed
    {
        if (! is_array($value)) {
            return null; // malformed: the caller fails closed
        }

        return ! array_is_list($value) && array_key_exists('per_ip', $value) ? $value['per_ip'] : self::DEFAULT_PER_IP;
    }

    private static function deviceKey(Request $request): ?string
    {
        $device = $request->header('X-Device-Id');

        return is_string($device) && $device !== '' ? hash('sha256', $device) : null;
    }

    /**
     * The phone's blind index (hex) for otp_verify (B-A4): the web session's when a sign-in is in progress (a form phone
     * that differs is refused), else the form's; null when neither names a phone (the IP count still applies).
     *
     * @throws HttpResponseException 422 phone_invalid
     */
    private static function phoneKey(Request $request): ?string
    {
        $typed = $request->input('phone');
        $session = self::sessionPhoneHash($request);

        if ($session !== null) {
            if ($typed !== null && $typed !== '') {
                $e164 = is_string($typed) ? BdPhone::tryParse($typed) : null;
                if ($e164 === null || ! hash_equals($session, BlindIndex::of(BlindIndex::PHONE, $e164))) {
                    throw new HttpResponseException(self::phoneRefused($request));
                }
            }

            return bin2hex($session);
        }

        $e164 = is_string($typed) ? BdPhone::tryParse($typed) : null;

        return $e164 === null ? null : bin2hex(BlindIndex::of(BlindIndex::PHONE, $e164));
    }

    /** 422 `phone_invalid`, shaped as Foundation's CodeProblem answers it (problem+json, or back with the flash). */
    private static function phoneRefused(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null) {
            return redirect()->back(303)->with(self::FLASH, ['code' => 'phone_invalid', 'minutes' => null, 'triesLeft' => null]);
        }

        $text = __('auth_errors.phone_invalid');

        return ProblemDetails::response($request, 422, 'phone_invalid', is_string($text) ? $text : 'phone_invalid');
    }
}
