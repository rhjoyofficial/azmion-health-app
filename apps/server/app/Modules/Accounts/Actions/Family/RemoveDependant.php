<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\RemovalReason;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Removes a dependant from the family (plan-WP-08 decision 13): `persons.deleted_at` and the member row's `left_at`, the
 * same moment, in one transaction. The record is kept; every access ends with it, and the managers may bring it back for
 * a while (decision 49). Needs a step-up and no cool-off; refused while another module holds something live, a booking say.
 */
final class RemoveDependant
{
    public function __construct(
        private readonly Families $families,
        private readonly PersonGuard $guard,
        private readonly SensitiveAction $sensitive,
        private readonly PersonDataRegistry $registry,
        private readonly LostRequests $requests,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string|null  $groupId  the group of the route; null (the app): the one group the dependant is in */
    public function handle(User $actor, ?string $groupId, string $personId, ?RemovalReason $reason = null): void
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);
        $groupId ??= $this->row($personId)->family_group_id ?? throw new NotFoundHttpException;
        $this->families->manager($actor, $groupId);
        if ($this->row($personId, $groupId) === null) {
            throw new NotFoundHttpException;
        }
        $this->sensitive->check($actor);

        DB::transaction(function () use ($actor, $groupId, $personId, $reason): void {
            $this->families->lock($groupId);
            $this->families->manager($actor, $groupId);
            $row = $this->row($personId, $groupId) ?? throw new NotFoundHttpException;
            $person = $this->guard->lock($personId);
            // Asked again under the locks: a child whose deletion was accepted a moment ago is switched off, and stays (CR-28).
            $this->guard->authorize($actor, $personId, Scope::Manage);
            if ($this->registry->liveItemsFor($personId) !== []) {
                throw new AccountsProblem('dependant_has_live_items', 409);
            }

            $now = $this->clock->now();
            $row->forceFill(['left_at' => $now, 'updated_at' => $now])->save();
            $person->forceFill(['deleted_at' => $now, 'updated_at' => $now])->save();
            $this->audit->audit('dependant.removed', $person, before: ['deleted_at' => null],
                after: ['deleted_at' => $now->toIso8601ZuluString('microsecond'), 'family_group_id' => $groupId], reason: $reason?->value);
            foreach ($this->families->otherManagers($groupId, $actor) as $manager) {
                AccountNotices::sendAfterCommit($manager, 'accounts.dependant_removed', ['name' => $person->display_name], personId: $personId);
            }
            $this->families->syncRoles($groupId);
            // A correction or a deletion asked for them ends too; an export keeps the restore window (RW8D1).
            $this->requests->closeAbout($personId);
        }, 2);
    }

    private function row(string $personId, ?string $groupId = null): ?FamilyMember
    {
        return FamilyMember::query()->where('person_id', $personId)->where('member_role', 'dependant')->whereNull('left_at')
            ->when($groupId !== null, fn ($query) => $query->where('family_group_id', $groupId))->first();
    }
}
