<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Alias `person:<scope>[,<scope>]` (plan-WP-08 decisions 2, 4, 19 and 40): the only way a route turns `{person}` into a
 * person. It asks PersonGuard for each scope in turn; the first yes decides, no yes is a 404 (never a 403), and a
 * person who is not the viewer's own also needs `accounts.acting_for.use`. It stands after `can:` and before the
 * controller, so a stranger's id answers 404 whatever the form holds. Without `{person}` (the `/me` routes) it binds the
 * viewer's own person. The audit context gets the role the viewer acts in: PAT for themselves, CG as a caregiver, FAD
 * for the rest.
 */
final class BindPerson
{
    private const string PERSON = 'accounts.person';

    private const string BASIS = 'accounts.person_basis';

    public function __construct(private readonly PersonGuard $guard) {}

    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $viewer = $request->user();
        if (! $viewer instanceof User) {
            throw new NotFoundHttpException;
        }
        $id = $request->route('person');
        if ($id === null) {
            $person = Person::query()->where('user_id', $viewer->id)->first() ?? throw new NotFoundHttpException;
            $id = $person->id;
        }
        $id = is_string($id) ? strtolower($id) : throw new NotFoundHttpException;

        $basis = $this->guard->authorize($viewer, $id, ...array_map(Scope::from(...), $scopes));

        $request->attributes->set(self::PERSON, $person ?? Person::query()->findOrFail($id));
        $request->attributes->set(self::BASIS, $basis);

        return $next($request);
    }

    /** The person this request is about. */
    public static function person(Request $request): Person
    {
        $person = $request->attributes->get(self::PERSON);

        return $person instanceof Person ? $person : throw new LogicException('this route has no `person:` middleware');
    }

    /** The basis the viewer holds on that person. */
    public static function basis(Request $request): PersonBasis
    {
        $basis = $request->attributes->get(self::BASIS);

        return $basis instanceof PersonBasis ? $basis : throw new LogicException('this route has no `person:` middleware');
    }
}
