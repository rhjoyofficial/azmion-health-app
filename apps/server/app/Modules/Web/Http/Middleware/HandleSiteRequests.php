<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Middleware;

use App\Core\Http\PublicUrl;
use App\Core\Ui\SharedUiProps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Inertia middleware of the public website (plan-WP-10 decision 5). It extends Inertia's own middleware and not
 * App\Http\Middleware\HandleInertiaRequests, whose handle() reads and spends the session's recovery-code notice.
 * Its shared props are SharedUiProps::forSite(): the same for every reader.
 */
final class HandleSiteRequests extends Middleware
{
    /** @var string */
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return SharedUiProps::forSite($request);
    }

    /**
     * A new build is out: the browser loads the page again. The parent takes the address from the request, host
     * included; here it is the configured public address with the path and query of the request (decision 9).
     */
    public function onVersionChange(Request $request, Response $response): Response
    {
        $reload = Inertia::location(PublicUrl::to($request->getRequestUri()));
        $reload->headers->set(Header::VERSION, Inertia::getVersion());

        return $reload;
    }

    /** The parent redirects to the page the visitor says they came from; the website never does (decision 9). */
    public function onEmptyResponse(Request $request, Response $response): Response
    {
        return $response;
    }
}
