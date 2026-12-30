<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Middleware;

use App\Modules\Prescriptions\Http\Site\CheckPageView;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands around the page that checks a paper (plan-WP-17 decision 32), outside the limiter, so that every answer has it: kept by nobody, in no
 * search engine, its address told to nobody, no script and nothing from elsewhere. Who asked too often reads words of this page: an answer
 * that looks like NOT FOUND would be taken for a false paper.
 */
final readonly class CheckPageAnswer
{
    private const array HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ];

    public function __construct(private CheckPageView $page) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = (string) $request->route('locale');
        app()->setLocale($locale);
        $answer = $next($request);
        // Only the limiter of the route says when to come back. The page's own 429, "too many wrong numbers", keeps its word GENUINE.
        $wait = $answer->headers->get('Retry-After');
        if ($answer->getStatusCode() === 429 && $wait !== null) {
            $answer = $this->page->tooMany($locale);
            $answer->headers->set('Retry-After', $wait);
        }
        foreach (self::HEADERS as $name => $value) {
            $answer->headers->set($name, $value);
        }

        return $answer;
    }
}
