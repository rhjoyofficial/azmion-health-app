<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequests;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The person of a data-rights route (plan-WP-08 decisions 29 and 49): `{person}`, or without it the viewer's own person.
 * It lets through whoever may ask for an export of that person: the person, a family manager, and the manager of a
 * dependant removed inside the restore window. That last one is why these routes do not use `person:`: the removal may
 * have taken the manager's last dependant and with it the role that holds `accounts.acting_for.use`, and the export of
 * the removed record must stay possible (the same reason RestoreDependant asks PersonAccess alone). Anyone else gets 404,
 * before any other middleware of the route looks at the request; so does a correction or a deletion asked for a removed
 * dependant. A list opens also to the managers of the group a person was removed from, once operations opened an export
 * for them (review RW8D1, H1). The Action asks again under the person row lock.
 */
final class BindDataSubject
{
    private const string PERSON = 'accounts.data_subject';

    public function __construct(private readonly DataRequests $requests) {}

    public function handle(Request $request, Closure $next): Response
    {
        $viewer = $request->user();
        if (! $viewer instanceof User) {
            throw new NotFoundHttpException;
        }
        $id = $request->route('person');
        if ($id === null) {
            $id = Person::query()->where('user_id', $viewer->id)->value('id');
        }
        if (! is_string($id)) {
            throw new NotFoundHttpException;
        }
        $id = strtolower($id);
        if ($request->isMethod('POST')) {
            // A POST names what it asks for: the ask is refused here, before the route looks at anything else of the request.
            $type = $request->input('type');
            $this->requests->authorize($viewer, $id, is_string($type) && in_array($type, DataRequests::TYPES, true) ? $type : 'export');
        } else {
            $this->requests->authorizeList($viewer, $id);
        }
        $request->attributes->set(self::PERSON, Person::query()->findOrFail($id));

        return $next($request);
    }

    public static function person(Request $request): Person
    {
        $person = $request->attributes->get(self::PERSON);

        return $person instanceof Person ? $person : throw new LogicException('this route has no BindDataSubject middleware');
    }
}
