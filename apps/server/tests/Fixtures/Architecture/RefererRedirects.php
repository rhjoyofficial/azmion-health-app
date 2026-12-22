<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;

/**
 * Planted violations for the rule "the Web module never redirects back or reads the Referer"
 * (tests/Architecture/RulesTest.php). Never run and never loaded by the app: the rule's own test reads this file.
 */
final class RefererRedirects
{
    /** @return list<RedirectResponse|string|null> */
    public function bad(Request $request): array
    {
        return [
            back(),
            Redirect::back(),
            redirect()->back(),
            app('url')->previous(),
            $request->headers->get('Referer'),
            $request->server->get('HTTP_REFERER'),
        ];
    }
}
