<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccessLogLists;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\Request;
use Inertia\Response;

/** "Who opened my record" (plan-WP-08 decision 20, PA-91): the own person and the dependants the viewer manages. */
final class AccessLogController
{
    public function __invoke(Request $request, AccessLogLists $lists): Response
    {
        $person = $request->query('filter');
        $person = is_array($person) && is_string($person['person'] ?? null) ? strtolower($person['person']) : null;

        return AccountPages::render('access-log', [
            'tabs' => AccountPages::tabs(BindPerson::person($request)),
            'filters' => ['person' => $person],
            ...$lists->forPage(AccountPages::user($request), ListQuery::from($request)),
        ]);
    }
}
