<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What every family Action does the same way (plan-WP-08 decisions 11 to 16): lock the group row, ask who the actor is in
 * that group, map the database's own refusals to their codes, and sync the roles of the adults afterwards. Lock order of
 * every write: the group row, then the person row, then the user rows (SyncPatientSideRoles, always last).
 */
final class Families
{
    public function __construct(private readonly SyncPatientSideRoles $roles, private readonly AuditContext $audit) {}

    /**
     * The group, its row locked by the same no-op UPDATE the member triggers make, so two member changes of one group
     * wait for each other (and at REPEATABLE READ the second one fails and is tried again).
     */
    public function lock(string $groupId): FamilyGroup
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a family lock lives in a transaction');
        }
        if (! Str::isUuid($groupId) || DB::update('UPDATE family_groups SET updated_at = updated_at WHERE id = ?', [$groupId]) === 0) {
            throw new NotFoundHttpException;
        }

        return FamilyGroup::query()->findOrFail($groupId);
    }

    /** The actor's own live row as holder or adult of the group; anyone else gets 404, so a group's id tells nothing. */
    public function adult(User $actor, string $groupId): FamilyMember
    {
        if (! Str::isUuid($groupId)) {
            throw new NotFoundHttpException;
        }

        $row = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])
            ->whereIn('person_id', Person::query()->open()->select('id')->where('user_id', $actor->id))
            ->first() ?? throw new NotFoundHttpException;
        $this->audit->setActorRole('FAD');

        return $row;
    }

    /** Whether a member id of a DELETE is the actor's own row (leave) or someone else's (remove, holder only). */
    public function isOwnRow(User $actor, string $groupId, string $memberId): bool
    {
        return $this->adult($actor, $groupId)->id === strtolower($memberId);
    }

    public function holder(User $actor, string $groupId): FamilyMember
    {
        $row = $this->adult($actor, $groupId);

        return $row->member_role === 'holder' ? $row : throw new NotFoundHttpException;
    }

    /**
     * May $user let an adult into this family: its live holder, with the permission of the invite routes. The one answer for
     * the send and for the accept, where $user is not the caller; so it writes nothing into the audit context.
     */
    public function mayInviteAdults(User $user, string $groupId): bool
    {
        return FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->where('member_role', 'holder')
            ->whereIn('person_id', Person::query()->open()->select('id')->where('user_id', $user->id))
            ->exists() && Gate::forUser($user)->allows(AccountPermissions::FAMILY);
    }

    /** A holder, or an adult with can_manage_dependants. */
    public function manager(User $actor, string $groupId): FamilyMember
    {
        $row = $this->adult($actor, $groupId);

        return $row->can_manage_dependants ? $row : throw new NotFoundHttpException;
    }

    /**
     * The person row of an account; 404 for an account without one. Like adult(), it names the role the actor acts in from
     * here on (decision 4): the web's middleware chose one before anyone knew what the request is about (review L1).
     */
    public function ownPerson(User $actor): Person
    {
        $person = Person::query()->open()->where('user_id', $actor->id)->first() ?? throw new NotFoundHttpException;
        $this->audit->setActorRole('PAT');

        return $person;
    }

    /**
     * Runs a member or invitation write and gives the database's two family refusals their codes. The database is the one
     * that counts (decision 12): a count here first would be a second truth.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function mapped(Closure $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (QueryException $e) {
            throw match (true) {
                str_contains($e->getMessage(), '(family member limit)') => new AccountsProblem('family_full', 409),
                str_contains($e->getMessage(), '(last-adult rule)') => new AccountsProblem('last_adult_with_dependants', 409),
                default => $e,
            };
        }
    }

    /** @return list<string> the user ids of the live adults of the group; true until commit once the group is locked */
    public function adultUserIds(string $groupId): array
    {
        return array_values(Person::query()->whereNotNull('user_id')
            ->whereIn('id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult']))
            ->pluck('user_id')->map(strval(...))->all());
    }

    /** Syncs FAD for every live adult of the group and for $also (people who just left it), in user id order. */
    public function syncRoles(string $groupId, User ...$also): void
    {
        $users = User::query()->whereKey($this->adultUserIds($groupId))->get()->concat($also)->unique('id')->sortBy('id');
        foreach ($users as $user) {
            $this->roles->handle($user);
        }
    }

    /**
     * The other live managers of the group, for the notices (decisions 13, 49).
     *
     * @return list<User>
     */
    public function otherManagers(string $groupId, User $actor): array
    {
        return array_values(User::query()->whereKeyNot($actor->id)->where('status', 'active')->whereIn('id', Person::query()->select('user_id')->whereNotNull('user_id')
            ->whereIn('id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->whereNull('left_at')
                ->whereIn('member_role', ['holder', 'adult'])->where('can_manage_dependants', true)))
            ->orderBy('id')->get()->all());
    }

    /**
     * This account is a live managing adult of the family the person is a live dependant of, whatever its login is now:
     * somebody who is switched off is still in the family. It opens nothing; PersonAccess decides who may read or act.
     */
    public function managesInRows(User $user, string $personId): bool
    {
        return $this->dependantsInRowsOf([$user->id])->where('person_id', $personId)->exists();
    }

    /**
     * Everybody these logins manage, by the same rule.
     *
     * @param  array<int, string>  $userIds
     * @return list<string> person ids
     */
    public function managedInRows(array $userIds): array
    {
        return array_values($this->dependantsInRowsOf($userIds)->distinct()->orderBy('person_id')->pluck('person_id')->all());
    }

    /**
     * @param  array<int, string>  $userIds
     * @return Builder<FamilyMember>
     */
    private function dependantsInRowsOf(array $userIds): Builder
    {
        return FamilyMember::query()->where('member_role', 'dependant')->whereNull('left_at')
            ->whereIn('family_group_id', FamilyMember::query()->select('family_group_id')->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])->where('can_manage_dependants', true)
                ->whereIn('person_id', Person::query()->select('id')->whereIn('user_id', $userIds)->whereNull('deleted_at')));
    }

    /**
     * managersOf() for a module that holds only the id (decision 3, Interfaces 20): empty for an unknown id and for an erased
     * person. The own login is there whatever its status, so whoever sends something outward asks SwitchedOffPeople first.
     *
     * @return list<User>
     */
    public function managersOfId(string $personId): array
    {
        $person = Str::isUuid($personId) ? Person::query()->find($personId) : null;

        return $person === null || $person->erased_at !== null ? [] : $this->managersOf($person);
    }

    /**
     * Whoever answers for this person (decisions 21, 22): the person's own account, else every live manager of the family
     * they are a dependant of.
     *
     * @return list<User>
     */
    public function managersOf(Person $person): array
    {
        if ($person->user_id !== null) {
            return array_values(User::query()->whereKey($person->user_id)->get()->all());
        }

        return array_values(User::query()->where('status', 'active')->whereIn('id', Person::query()->select('user_id')->whereNotNull('user_id')
            ->whereIn('id', FamilyMember::query()->select('person_id')->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])->where('can_manage_dependants', true)
                ->whereIn('family_group_id', FamilyMember::query()->select('family_group_id')->where('person_id', $person->id)->where('member_role', 'dependant')->whereNull('left_at'))))
            ->orderBy('id')->get()->all());
    }

    /**
     * managersOfId() for many people at once, in three statements, with the same answer for each: nobody for an erased person,
     * and the managers of a removed or a switched-off one too, because PersonAccess says the no about them, scope by scope.
     *
     * @param  list<string>  $personIds
     * @return array<string, list<User>> by person id, for every id asked
     */
    public function managersOfIds(array $personIds): array
    {
        $people = Person::query()->whereIn('id', $personIds)->whereNull('erased_at')->toBase()->pluck('user_id', 'id');
        $userIds = $people->map(fn (?string $own): array => $own === null ? [] : [$own])->all();
        $rows = DB::table('family_members as child')->join('family_members as adult', 'adult.family_group_id', '=', 'child.family_group_id')
            ->join('persons as manager', 'manager.id', '=', 'adult.person_id')
            ->whereIn('child.person_id', $people->filter(fn (?string $own): bool => $own === null)->keys())->where('child.member_role', 'dependant')->whereNull('child.left_at')
            ->whereNull('adult.left_at')->whereIn('adult.member_role', ['holder', 'adult'])->where('adult.can_manage_dependants', true)
            ->whereNotNull('manager.user_id')->get(['child.person_id', 'manager.user_id']);
        foreach ($rows as $row) {
            $userIds[$row->person_id][] = $row->user_id;
        }
        $users = User::query()->whereIn('id', array_unique(array_merge(...array_values($userIds))))->get()->keyBy('id');

        $managers = [];
        foreach ($personIds as $personId) {
            $own = $people[strtolower($personId)] ?? null;
            $ids = array_unique($userIds[strtolower($personId)] ?? []);
            sort($ids, SORT_STRING);
            $known = array_filter(array_map(fn (string $id): ?User => $users->get($id), $ids));
            $managers[$personId] = array_values(array_filter($known, fn (User $user): bool => $own !== null || $user->status === 'active'));
        }

        return $managers;
    }
}
