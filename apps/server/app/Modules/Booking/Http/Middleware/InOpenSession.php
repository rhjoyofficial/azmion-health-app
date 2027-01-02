<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Middleware;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Booking\Support\OpenHelp;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Stands before every address inside a session of a health worker (plan-WP-24 decision 23): the session is open and the worker's own, proved
 * anew at each request and before anything that was sent is looked at. A session that is over and one that never was are the same 404.
 */
final readonly class InOpenSession
{
    private const string KEEPS = 'hw.open_help';

    public function __construct(private HelpSessions $sessions) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $request->attributes->set(self::KEEPS, $this->sessions->open(AccountPages::user($request), (string) $request->route('session')));
        } catch (NotFoundHttpException $over) {
            // It may have ended somewhere else, and this browser still holds its pages: the next page throws them away.
            Inertia::clearHistory();

            throw $over;
        }

        return $next($request);
    }

    public static function help(Request $request): OpenHelp
    {
        $help = $request->attributes->get(self::KEEPS);

        return $help instanceof OpenHelp ? $help : throw new LogicException('this address stands outside a session');
    }
}
