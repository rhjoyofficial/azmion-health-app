<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Accounts\Support\SharingLists;
use Illuminate\Support\Facades\DB;

/**
 * Sets what the other adults of the family may see of a person the actor manages (plan-WP-08 decisions 8, 17, 46). The
 * save names every share there is to be; an adult it does not name keeps nothing. It is worked out as a difference: a
 * scope that goes is revoked, one that comes is a new row, one that stays is not touched. The grants of a caregiver link
 * and of a doctor are never changed here. Sharing more asks for a fresh step-up and waits for the cool-off; sharing less
 * never does.
 */
final class SetSharing
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly AccessLock $lock,
        private readonly SharingLists $lists,
        private readonly GrantAccess $grant,
        private readonly RevokeAccess $revoke,
        private readonly SensitiveAction $sensitive,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, list<string>>  $wanted  user id => scopes, checked by the Form Request
     * @param  string|null  $sent  the version of the page or GET the ticks were made on
     */
    public function handle(User $actor, string $personId, array $wanted, ?string $sent): void
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);

        DB::transaction(function () use ($actor, $personId, $wanted, $sent): void {
            $person = $this->lock->person($personId);
            // Asked again under the lock: the actor may have been removed from the family in between.
            $this->guard->authorize($actor, $personId, Scope::Manage);

            $grants = $this->lists->grants($personId);
            if (! ETag::matches($sent, SharingLists::version($grants))) {
                throw new StaleWrite;
            }

            $wanted = array_filter($wanted);
            $live = $this->lists->sharedScopes($grants);
            $added = [];
            foreach ($wanted as $userId => $scopes) {
                foreach (array_diff($scopes, $live[$userId] ?? []) as $scope) {
                    $added[] = [$userId, Scope::from($scope)];
                }
            }
            // Asked of whoever gets something new: an adult who only keeps what they have may be locked by now.
            $offered = array_column(array_filter($this->lists->adults($personId), fn (array $adult): bool => $adult['active']), 'userId');
            if (array_diff(array_column($added, 0), $offered) !== []) {
                throw new AccountsProblem('scope_not_offered', field: 'grants');
            }
            if ($added !== []) {
                $this->sensitive->check($actor);
            }

            $revoked = 0;
            foreach ($grants->where('source', 'family_share') as $row) {
                $works = in_array($row->scope, $live[(string) $row->grantee_id] ?? [], true);
                if ($works && ! in_array($row->scope, $wanted[(string) $row->grantee_id] ?? [], true)) {
                    $revoked += $this->revoke->handle($actor, $row, 'sharing_changed') ? 1 : 0;
                }
            }
            foreach ($added as [$userId, $scope]) {
                $this->grant->handle($actor, $personId, 'family_share', 'user', $userId, $scope);
            }
            if ($added !== [] || $revoked > 0) {
                $this->audit->audit('sharing.changed', $person, after: ['granted_count' => count($added), 'revoked_count' => $revoked]);
            }
        }, 2);
    }
}
