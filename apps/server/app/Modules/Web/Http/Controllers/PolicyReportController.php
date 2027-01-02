<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * POST /policy-reports: a browser says what the policy of a page (Core PagePolicy) stopped or would have stopped. Anybody can send anything here,
 * so it says nothing back and keeps three words: the rule, the page as our route list names it (no id, no query) and the host.
 * The same way a page tells that it broke while it was shown (kit/theme/page-guard.tsx): the kind of the error and the page, never its words.
 */
final class PolicyReportController
{
    private const int LONGEST = 8192;

    /** The kinds of errors of a browser; anything else is written down as 'Error'. */
    private const array ERRORS = ['TypeError', 'RangeError', 'ReferenceError', 'SyntaxError', 'URIError', 'AggregateError'];

    private const array WORDS = ['inline', 'eval', 'wasm-eval', 'data', 'blob'];

    public function __invoke(Request $request): Response
    {
        $body = (string) $request->getContent();
        $report = strlen($body) > self::LONGEST ? null : json_decode($body, true);
        $broken = is_array($report) ? ($report['page-error'] ?? null) : null;
        if (is_array($broken)) {
            $name = $broken['name'] ?? null;
            self::keep('page error: a page broke while a browser showed it', ['check' => 'page-error', 'route' => self::page($broken['document-uri'] ?? null),
                'reason' => in_array($name, self::ERRORS, true) ? $name : 'Error']);

            return response()->noContent();
        }
        $report = is_array($report) ? ($report['csp-report'] ?? null) : null;
        if (is_array($report)) {
            $rule = $report['effective-directive'] ?? null;
            $from = self::from($report['blocked-uri'] ?? null);
            if (is_string($rule) && preg_match('/^[a-z-]{5,30}$/D', $rule) === 1 && $from !== null) {
                self::keep('page policy: a browser was stopped, or would have been', ['check' => $rule, 'route' => self::page($report['document-uri'] ?? null), 'reason' => $from]);
            }
        }

        return response()->noContent();
    }

    /**
     * Once an hour the same.
     *
     * @param  array{check: string, route: string, reason: string}  $line  the names are words our log keeps (AllowlistProcessor)
     */
    private static function keep(string $message, array $line): void
    {
        if (Cache::add('policy-report:'.hash('xxh128', implode(' ', $line)), true, 3600)) {
            Log::warning($message, $line);
        }
    }

    /** The host alone; null for what is not of a page, such as an extension of the browser. */
    private static function from(mixed $blocked): ?string
    {
        if (in_array($blocked, self::WORDS, true)) {
            return $blocked;
        }

        return is_string($blocked) && preg_match('#^(?:https?|wss?)://[a-z0-9.-]{1,100}(?::\d{1,5})?(?=[/?\#]|$)#i', $blocked, $found) === 1 ? $found[0] : null;
    }

    private static function page(mixed $address): string
    {
        try {
            return Route::getRoutes()->match(Request::create((string) parse_url(is_string($address) ? $address : '', PHP_URL_PATH)))->uri();
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
