<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Core\Http\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `if-match` (plan-WP-08 decision 8, independent check of the shared base finding C-3): on the three versioned
 * Accounts API writes (the two profile PATCHes and the sharing PUT), and since WP-12 on the move, the cancel and the form of a
 * booking, a missing or empty `If-Match`
 * answers 428 `precondition_required` before the controller runs. A version that is sent is compared by the Action
 * (ETag: 412 when it is old), never here. tests/Feature/Accounts/AccountsRoutesTest.php holds the routes that carry it.
 */
final class RequireIfMatch
{
    public function handle(Request $request, Closure $next): Response
    {
        if (trim((string) $request->header('If-Match')) === '') {
            return ProblemDetails::response($request, 428, 'precondition_required', __('accounts_errors.precondition_required'));
        }

        return $next($request);
    }
}
