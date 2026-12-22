<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Alias `person:<scope>[,<scope>]` (plan-WP-08 decisions 2, 4, 19 and 40): the only way a route turns `{person}` into a
 * person. It asks PersonAccess for each scope in turn; the first yes decides, no yes is a 404 (never a 403), and a
 * person who is not the viewer's own also needs `accounts.acting_for.use`. It stands after `can:` and before the
 * controller, so a stranger's id answers 404 whatever the form holds. Without `{person}` (the `/me` routes) it binds the
 * viewer's own person. The audit context gets the role the viewer acts in: PAT for themselves, CG as a caregiver, FAD
 * for the rest.
 */
final class BindPerson
{
    private const string PERSON = 'accounts.person';

    private const string BASIS = 'accounts.person_basis';

    public function __construct(private readonly PersonAccess $access, private readonly AuditContext $audit) {}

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

        $basis = null;
        foreach ($scopes as $scope) {
            $basis ??= $this->access->allows($viewer, $id, Scope::from($scope));
        }
        if ($basis === null || ($basis !== PersonBasis::Own && ! Gate::forUser($viewer)->allows(AccountPermissions::ACTING_FOR))) {
            throw new NotFoundHttpException;
        }
        $this->audit->setActorRole(match ($basis) {
            PersonBasis::Own => 'PAT',
            PersonBasis::Caregiver => 'CG',
            PersonBasis::FamilyManager, PersonBasis::Shared => 'FAD',
        });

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
