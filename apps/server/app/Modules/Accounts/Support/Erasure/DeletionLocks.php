<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Families;
use App\Modules\Foundation\Support\SecondStepLock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The locks under which a deletion is warned of, stopped or carried out (plan-WP-08 decision 33, "Lock order"): (1) every
 * family the person is or was in, in id order; (2) the person; (3) in id order ALL logins the run can touch: their own,
 * the adults of those families (their roles are synced, and they are who a notice goes to) and the other side of every open
 * caregiver link; (4) the open links, the live grants and the member rows; (6) the request. What was read before the locks
 * is read again under them: when it changed, everything is rolled back and taken once more.
 */
final class DeletionLocks
{
    public function __construct(
        private readonly Families $families,
        private readonly DataRequests $requests,
        private readonly SecondStepLock $logins,
    ) {}

    /**
     * Runs $work in a transaction that is tried twice on a deadlock or a serialization failure, and once more when the
     * people moved between the read and the locks.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        try {
            return DB::transaction($work, 2);
        } catch (ScopeMoved) {
            return DB::transaction($work, 2);
        }
    }

    /**
     * Takes every lock and gives the request as it stands under them, or null when it is no longer a deletion that waits.
     *
     * @throws ScopeMoved
     */
    public function take(string $requestId): ?DataRightsRequest
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the locks of a deletion live in the transaction that acts on it');
        }
        $this->around($this->requests->find($requestId)->person_id);
        $request = DataRightsRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

        return $request->type === 'deletion' && $request->status === 'switched_off' ? $request : null;
    }

    /**
     * Every lock but that of the request, for an erasure that has none yet (EraseAgain). The request comes last, as in take().
     *
     * @throws ScopeMoved
     */
    public function around(string $personId): Person
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the locks of a deletion live in the transaction that acts on it');
        }
        $groups = $this->groupsOf($personId);
        foreach ($groups as $groupId) {
            $this->families->lock($groupId);
        }
        $person = $this->requests->lockPerson($personId);
        if ($this->groupsOf($personId) !== $groups) {
            throw new ScopeMoved('the families of this person changed before they were locked');
        }

        $logins = $this->loginsOf($person, $groups);
        foreach ($logins as $userId) {
            $this->logins->lockUser($userId);
        }
        if (array_diff($this->loginsOf($person->refresh(), $groups), $logins) !== []) {
            throw new ScopeMoved('the logins around this person changed before they were locked');
        }

        $this->linksOf($person)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::select('SELECT id FROM access_grants WHERE revoked_at IS NULL AND (person_id = ? OR grantee_id = ?) ORDER BY id FOR UPDATE', [$person->id, $person->user_id ?? $person->id]);
        FamilyMember::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get(['id']);

        return $person;
    }

    /** @return list<string> */
    private function groupsOf(string $personId): array
    {
        return array_values(FamilyMember::query()->where('person_id', $personId)->distinct()->orderBy('family_group_id')->pluck('family_group_id')->map(strval(...))->all());
    }

    /**
     * @param  list<string>  $groups
     * @return list<string>
     */
    private function loginsOf(Person $person, array $groups): array
    {
        $links = $this->linksOf($person)->get(['person_id', 'caregiver_user_id']);
        $people = Person::query()->whereNotNull('user_id')->where(fn (Builder $who) => $who
            ->whereKey($person->id)
            ->orWhereIn('id', $links->pluck('person_id')->all())
            ->orWhereIn('id', FamilyMember::query()->select('person_id')->whereIn('family_group_id', $groups)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])));
        $logins = $people->pluck('user_id')->concat($links->pluck('caregiver_user_id'))->map(strval(...))->unique()->sort()->values()->all();

        return array_values($logins);
    }

    /** @return Builder<CaregiverLink> the links that are not ended, in both directions */
    private function linksOf(Person $person): Builder
    {
        return CaregiverLink::query()->whereIn('status', ['invited', 'active'])
            ->where(fn (Builder $side) => $side->where('person_id', $person->id)->when($person->user_id !== null, fn (Builder $side) => $side->orWhere('caregiver_user_id', $person->user_id)));
    }
}
