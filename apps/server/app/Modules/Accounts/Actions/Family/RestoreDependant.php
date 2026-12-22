<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Brings a removed dependant back inside the restore window (plan-WP-08 decision 49): the same member row and the person
 * become live again in one transaction. The actor holds `removed_record`, so an active manager of the group exists by
 * definition. The place counts again: a full group answers 409 `family_full`. No step-up: it undoes, it opens nothing new
 * to anyone who did not manage the dependant before.
 */
final class RestoreDependant
{
    public function __construct(
        private readonly Families $families,
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string|null  $groupId  the group of the route; null (the app): the group the dependant was removed from */
    public function handle(User $actor, ?string $groupId, string $personId): Person
    {
        // Not through PersonGuard, on purpose: the removal may have taken the actor's last dependant and with it the role
        // that holds `accounts.acting_for.use`, and undoing must stay possible (review M3).
        $this->access->authorize($actor, $personId, Scope::RemovedRecord);
        $row = $this->row($personId);
        if ($groupId !== null && $row->family_group_id !== $groupId) {
            throw new NotFoundHttpException;
        }
        $groupId = $row->family_group_id;

        return DB::transaction(function () use ($actor, $groupId, $personId): Person {
            $this->families->lock($groupId);
            $this->families->manager($actor, $groupId);
            $person = Person::query()->whereKey($personId)->whereNotNull('deleted_at')->whereNull('erased_at')->lockForUpdate()->first()
                ?? throw new NotFoundHttpException;
            $row = $this->row($personId);

            $now = $this->clock->now();
            $before = $person->deleted_at;
            $person->forceFill(['deleted_at' => null, 'updated_at' => $now])->save();
            $this->families->mapped(fn (): bool => $row->forceFill(['left_at' => null, 'updated_at' => $now])->save());
            $this->audit->audit('dependant.restored', $person, before: ['deleted_at' => (string) $before], after: ['deleted_at' => null, 'family_group_id' => $groupId]);
            foreach ($this->families->otherManagers($groupId, $actor) as $manager) {
                AccountNotices::sendAfterCommit($manager, 'accounts.dependant_restored', ['name' => $person->display_name], personId: $personId);
            }
            $this->families->syncRoles($groupId);

            return $person;
        }, 2);
    }

    /** The member row the removal ended: the last one left. */
    private function row(string $personId): FamilyMember
    {
        return FamilyMember::query()->where('person_id', $personId)->where('member_role', 'dependant')->whereNotNull('left_at')
            ->orderByDesc('left_at')->orderByDesc('id')->first() ?? throw new NotFoundHttpException;
    }
}
