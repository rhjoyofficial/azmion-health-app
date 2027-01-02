<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who works which data-rights request on AD-23 (plan-WP-08 decisions 35 and 40; spec/03 M02 "Process data rights
 * requests"): operations and admins every request, a doctor and the medical lead only what is assigned to them (S*).
 * Holding the key is necessary, never enough: a role this policy has no rule for gets no, whatever keys it was given.
 * A request the reader may not see answers 404.
 */
final class DataRightsRequestPolicy extends BasePolicy
{
    private const array ALL = ['OPS', 'ADM'];

    private const array ASSIGNED = ['DOC', 'ML'];

    public function __construct(private readonly PermissionSet $permissions) {}

    public function viewAny(User $user): bool
    {
        return $this->reach($user) !== null;
    }

    public function view(User $user, DataRightsRequest $request): Response
    {
        return match ($this->reach($user)) {
            'all' => Response::allow(),
            'assigned' => $request->assigned_to === $user->id ? Response::allow() : $this->notFound(),
            null => $this->notFound(),
        };
    }

    public function update(User $user, DataRightsRequest $request): Response
    {
        return $this->view($user, $request);
    }

    /** Opens a request for a dependant removed past the restore window (decision 49): operations and admins only. */
    public function create(User $user): bool
    {
        return $this->reach($user) === 'all';
    }

    /** Switches the person off until the date (CR-28, decision 33): admins alone, with their own key. */
    public function accept(User $user, DataRightsRequest $request): Response
    {
        $view = $this->view($user, $request);
        if ($view->denied()) {
            return $view;
        }

        return Gate::forUser($user)->allows(DataRequests::ACCEPT_DELETION) && in_array('ADM', $this->permissions->rolesFor($user), true)
            ? Response::allow() : Response::deny();
    }

    public function undoAccept(User $user, DataRightsRequest $request): Response
    {
        return $this->accept($user, $request);
    }

    public function noticeAgain(User $user, DataRightsRequest $request): Response
    {
        return $this->accept($user, $request);
    }

    /**
     * The requests on the reader's list, as SQL: the same rule as view().
     *
     * @return Builder<DataRightsRequest>
     */
    public function visible(User $user): Builder
    {
        $query = DataRightsRequest::query();

        return match ($this->reach($user)) {
            'all' => $query,
            'assigned' => $query->where('assigned_to', $user->id),
            null => $query->whereRaw('false'),
        };
    }

    /** @return 'all'|'assigned'|null */
    private function reach(User $user): ?string
    {
        if (! Gate::forUser($user)->allows(DataRequests::PROCESS)) {
            return null;
        }
        $roles = $this->permissions->rolesFor($user);

        return match (true) {
            array_intersect(self::ALL, $roles) !== [] => 'all',
            array_intersect(self::ASSIGNED, $roles) !== [] => 'assigned',
            default => null,
        };
    }
}
