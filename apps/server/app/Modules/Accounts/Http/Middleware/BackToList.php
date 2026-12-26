<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Modules\Accounts\Support\AccountsProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the web forms that act on one member, invitation, link or row of a record: a button in an old tab, on
 * something that is gone meanwhile, brings the person back to that list with one sentence instead of a bare 404. It reads
 * the finished answer and never why it was refused, so an id of a stranger and an id nobody has look the same. A page that
 * is opened keeps its 404, and so does the app, which has routes of its own.
 */
final class BackToList
{
    /** As middleware of a route: back to the family page, or to the caregivers page. */
    public const string FAMILY = self::class.':/app/family';

    public const string CAREGIVERS = self::class.':/app/caregivers';

    /** Back to the record, for one row of it. Stands behind `person:manage`: a record the viewer may not change keeps its 404. */
    public const string RECORD = self::class.':/app/people/{person}';

    /** Back to Privacy and sharing, for one line of it. Behind `person:manage`, as RECORD. */
    public const string SHARING = self::class.':/app/people/{person}/sharing';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string $list): Response
    {
        $answer = $next($request);
        if ($answer->getStatusCode() !== 404 || $request->isMethodSafe() || $request->header('X-Inertia') === null) {
            return $answer;
        }

        $person = $request->route('person');

        return redirect()->to(str_replace('{person}', is_string($person) ? $person : '', $list), 303)->withErrors(['form' => (new AccountsProblem('list_changed', 404))->words()]);
    }
}
