<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditActorReader;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The families of an account whose number comes back (plan-WP-08 decision 37, the way back point 9). An adult who came in by
 * an invitation this account sent since the wrong move leaves, as if the holder had taken them out, and so does whoever such
 * an adult let in when they held the family. A holder's place that went to one of them comes back to the account first.
 * Nobody who is switched off (CR-28) is given a family: they cannot sign in to keep it. That holds for the account too: when
 * a deletion its owner asked for before the move stands, the family goes to an adult who stays.
 * What a real person may have needed stands and is named to staff by changes(): a place given to somebody who was there
 * before, a dependant removed, a family left.
 *
 * Lock order: lock() is called BEFORE the approval takes the account, and takes what every family Action takes, in its order:
 * the groups, the persons, then every user row in id order, the account among them. RemoveFamilyAdult holds a group and then
 * syncs the roles of its adults: an approval that held the account and only then asked for the group would close a circle.
 * The account is locked while its number may come back, so nobody new comes in on its word between the look and the locks.
 */
final class FamiliesSinceMove
{
    private const string TIME = 'Y-m-d H:i:s.uP';

    private const array ADULTS = ['holder', 'adult'];

    /** The refusal when nobody but a switched-off adult is left in a family (review RW8F1, L2). */
    public const string HEIR_OFF = 'phone_move_heir_switched_off';

    public function __construct(
        private readonly Families $families,
        private readonly FamilyShares $shares,
        private readonly GrantsSinceMove $grants,
        private readonly EndSentInvitations $invitations,
        private readonly AuditLogger $audit,
        private readonly AuditActorReader $trail,
    ) {}

    public function lock(string $accountId, CarbonImmutable $since): void
    {
        $own = $this->personOf($accountId);
        if ($own === null) {
            return;
        }
        $groups = $this->groupIds($own, $since);
        foreach ($groups as $groupId) {
            $this->families->lock($groupId);
        }
        $live = FamilyMember::query()->whereIn('family_group_id', $groups)->whereNull('left_at');
        Person::query()->where(fn (Builder $who) => $who->whereKey($own->id)
            ->orWhereIn('id', (clone $live)->select('person_id')->where('member_role', 'dependant')))->orderBy('id')->lockForUpdate()->get(['id']);
        $adults = Person::query()->whereIn('id', (clone $live)->select('person_id')->whereIn('member_role', self::ADULTS))->pluck('user_id');
        $senders = $adults->push($accountId)->unique()->all();
        $caregivers = CaregiverLink::query()->whereIn('invited_by', $senders)->where('status', 'active')->where('created_at', '>=', $since->format(self::TIME))->pluck('caregiver_user_id');
        User::query()->whereKey([...$senders, ...$caregivers->all()])->orderBy('id')->lock('for no key update')->get(['id']);
    }

    /**
     * Would a family of the account have dependants and nobody who can keep them, once those who came in since the move are
     * out and if the account itself stayed switched off? Then its owner has to come back too (DeletionsSinceMove): the
     * last-adult rule lets nobody else be taken out. Asked after lock(), before anything is written.
     */
    public function needOwner(string $accountId, CarbonImmutable $since): bool
    {
        $own = $this->personOf($accountId);
        foreach ($own === null ? [] : $this->groupIds($own, $since) as $groupId) {
            $leaving = $this->leaving($groupId, $accountId, $since);
            $inIt = $this->rowsOf($groupId, $own->id)->whereNull('left_at')->exists() || $leaving->contains('member_role', 'holder');
            if ($inIt && LastKeepers::noneWithout($groupId, [$own->id, ...array_values($leaving->pluck('person_id')->map(strval(...))->all())])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The accounts that go with the move, by family: who came in since on its word.
     *
     * @return array<string, list<string>> family id => user ids
     */
    public function goingWith(string $accountId, CarbonImmutable $since): array
    {
        $own = $this->personOf($accountId);
        $going = [];
        foreach ($own === null ? [] : $this->groupIds($own, $since) as $groupId) {
            $users = $this->leaving($groupId, $accountId, $since)->map(fn (FamilyMember $row): ?string => $row->person?->user_id)->filter(fn (?string $id): bool => $id !== null)->values()->all();
            if ($users !== []) {
                $going[$groupId] = array_values($users);
            }
        }

        return $going;
    }

    /** In the transaction of the approval, after lock(). $at is the time the number came back. */
    public function end(User $staff, User $account, CarbonImmutable $since, CarbonImmutable $at): void
    {
        $own = $this->personOf($account->id);
        if ($own === null) {
            return;
        }
        $without = [];
        foreach (FamilyGroup::query()->whereKey($this->groupIds($own, $since))->orderBy('id')->get() as $group) {
            $leaving = $this->leaving($group->id, $account->id, $since);
            if ($leaving->contains('member_role', 'holder')) {
                $without[] = $group;

                continue;
            }
            $this->takeOut($staff, $group, $leaving, $at);
        }
        if ($without === []) {
            return;
        }
        // One family a person: the one the account was in first gets it back, and any other it holds or gave away finds
        // another holder or closes. All of those began since the move: to invite an adult the account held the first one.
        $joined = fn (FamilyGroup $group): string => (string) $this->rowsOf($group->id, $own->id)->min('joined_at');
        usort($without, fn (FamilyGroup $a, FamilyGroup $b): int => [$joined($a), $a->id] <=> [$joined($b), $b->id]);
        $first = array_shift($without);
        $held = FamilyGroup::query()->whereIn('id', FamilyMember::query()->select('family_group_id')->where('person_id', $own->id)->where('member_role', 'holder')->whereNull('left_at'))->first();
        foreach (array_filter([...$without, $held]) as $group) {
            $this->settle($staff, $account, $own, $group, $since, $at);
        }
        if ($account->status !== 'active') {
            $this->settle($staff, $account, $own, $first, $since, $at);

            return;
        }
        $this->takeBack($staff, $account, $own, $first, $this->leaving($first->id, $account->id, $since), $at);
    }

    /**
     * What has changed in the families of the account since the move and is not undone, the oldest first: for the page of the
     * way back, before its decision and after it.
     *
     * @return list<array{what: 'holder_given'|'dependant_removed'|'family_left', familyName: string, name: string|null, personId: string|null, at: CarbonImmutable}>
     */
    public function changes(PhoneChangeRequest $request, CarbonImmutable $since): array
    {
        $own = $this->personOf($request->user_id);
        if ($own === null) {
            return [];
        }
        $until = $request->completed_at;
        $inTime = fn (?CarbonImmutable $at): bool => $at !== null && ! $at->lessThan($since) && ($until === null || ! $at->greaterThan($until));
        $given = [];
        foreach (array_filter([$request->user_id, $request->approved_by]) as $who) {
            foreach ($this->trail->since($who, ['family_group.holder_transferred'], $since) as $row) {
                $given[$row['subject_id']] ??= CarbonImmutable::parse($row['occurred_at']);
            }
        }

        $changes = [];
        foreach (FamilyGroup::query()->whereKey($this->groupIds($own, $since))->get() as $group) {
            $comesBack = $this->leaving($group->id, $request->user_id, $since)->contains('member_role', 'holder');
            $mine = $this->rowsOf($group->id, $own->id)->orderByRaw('left_at DESC NULLS FIRST')->first();
            if (! $comesBack && $mine !== null && $inTime($mine->left_at)) {
                $changes[] = ['what' => 'family_left', 'familyName' => $group->name, 'name' => null, 'personId' => null, 'at' => $mine->left_at];
            }
            if (! $comesBack && $group->holder_user_id !== $request->user_id && $inTime($given[$group->id] ?? null)) {
                $holder = $this->personOf($group->holder_user_id);
                $changes[] = ['what' => 'holder_given', 'familyName' => $group->name, 'name' => $holder?->display_name, 'personId' => null, 'at' => $given[$group->id]];
            }
            $removed = FamilyMember::query()->with('person')->where('family_group_id', $group->id)->where('member_role', 'dependant')
                ->where('left_at', '>=', $since->format(self::TIME))->get();
            foreach ($removed as $row) {
                if ($row->person?->deleted_at !== null && $row->person->erased_at === null && $inTime($row->left_at)) {
                    $changes[] = ['what' => 'dependant_removed', 'familyName' => $group->name, 'name' => $row->person->display_name, 'personId' => $row->person_id, 'at' => $row->left_at];
                }
            }
        }
        usort($changes, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $changes;
    }

    /**
     * The live adults of the group who came in since the move by an invitation of the account, or of somebody who did. Each
     * by the invitation they accepted last: who was taken out and asked again by a member from before is that member's guest.
     *
     * @return Collection<int, FamilyMember>
     */
    private function leaving(string $groupId, string $accountId, CarbonImmutable $since): Collection
    {
        $from = $since->format(self::TIME);
        $accepted = AccountInvitation::query()->where('family_group_id', $groupId)->where('kind', 'family_adult')->where('status', 'accepted')
            ->where('created_at', '>=', $from)->where('accepted_user_id', '<>', $accountId)->orderBy('responded_at')->orderBy('id')
            ->get(['id', 'invited_by', 'accepted_user_id'])->keyBy('accepted_user_id');
        $came = [];
        $senders = [$accountId];
        while ($senders !== []) {
            $senders = $accepted->whereIn('invited_by', $senders)->keys()->map(strval(...))->reject(fn (string $id): bool => in_array($id, $came, true))->values()->all();
            $came = [...$came, ...$senders];
        }

        return FamilyMember::query()->with('person')->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', self::ADULTS)
            ->where('joined_at', '>=', $from)->whereIn('person_id', Person::query()->select('id')->whereIn('user_id', $came))->orderBy('id')->get()->toBase();
    }

    /**
     * The steps of RemoveFamilyAdult for each of them.
     *
     * @param  Collection<int, FamilyMember>  $leaving
     */
    private function takeOut(User $staff, FamilyGroup $group, Collection $leaving, CarbonImmutable $at): void
    {
        $people = array_values(FamilyMember::query()->where('family_group_id', $group->id)->where('member_role', 'dependant')->pluck('person_id')->map(strval(...))->all());
        $gone = [];
        foreach ($leaving as $row) {
            $person = Person::query()->findOrFail($row->person_id);
            $gone[] = $user = User::query()->findOrFail($person->user_id);
            $this->leave($row, $at, 'family_member.removed');
            $this->shares->end($staff, $group->id, $person, $user);
            $this->grants->endGivenBy($staff, $user, $row->joined_at, $people);
            AccountNotices::sendAfterCommit($user, 'accounts.family_member_removed', ['family' => $group->name]);
        }
        $this->families->syncRoles($group->id, ...$gone);
        foreach ($gone as $user) {
            $this->shares->endInvitations($group->id, $user);
        }
    }

    private function leave(FamilyMember $row, CarbonImmutable $at, string $action): void
    {
        $row->forceFill(['left_at' => $at, 'updated_at' => $at])->save();
        $this->audit->audit($action, $row, before: ['left_at' => null], after: ['left_at' => $at->toIso8601ZuluString('microsecond')], reason: GrantsSinceMove::REASON);
    }

    /**
     * The account holds this family again, also when it had left it or was taken out: else the adult it let in would be the
     * one who keeps the dependants.
     *
     * @param  Collection<int, FamilyMember>  $leaving
     */
    private function takeBack(User $staff, User $account, Person $own, FamilyGroup $group, Collection $leaving, CarbonImmutable $at): void
    {
        $mine = $this->rowsOf($group->id, $own->id)->orderByRaw('left_at DESC NULLS FIRST')->firstOrFail();
        $holder = $leaving->firstOrFail('member_role', 'holder');
        $wasOut = $mine->left_at;
        $holder->forceFill(['member_role' => 'adult', 'updated_at' => $at])->save();
        if ($wasOut === null) {
            $mine->forceFill(['member_role' => 'holder', 'can_manage_dependants' => true, 'updated_at' => $at])->save();
        } else {
            // In one statement, because the limit and the last-adult rule are asked after it: a full family has no place for the
            // account until the other one is out, and a family with dependants cannot be without both.
            $time = $at->format(self::TIME);
            DB::update('UPDATE family_members SET left_at = CASE WHEN id = ? THEN NULL ELSE CAST(? AS timestamptz) END, member_role = CASE WHEN id = ? THEN \'holder\' ELSE member_role END,
                can_manage_dependants = true, updated_at = ? WHERE id IN (?, ?)', [$mine->id, $time, $mine->id, $time, $mine->id, $holder->id]);
            $this->audit->audit('family_member.returned', $mine, before: ['left_at' => $wasOut->toIso8601ZuluString('microsecond')], after: ['left_at' => null], reason: GrantsSinceMove::REASON);
        }
        $this->pointAt($group, $mine, $at);
        AccountNotices::sendAfterCommit($account, 'accounts.holder_transferred', ['family' => $group->name]);
        $this->takeOut($staff, $group, $leaving, $at);
        $this->invitations->endFamilyAdults($group->id);
    }

    /**
     * A family that cannot stay with the account or with whom it gave it to: the adult who stays and was there longest holds
     * it, one who looks after the dependants already before any other. One with no other adult closes, its dependants removed
     * as RemoveDependant removes them (the records are kept).
     *
     * @throws AccountsProblem 409, nothing changed, staff settle it first: phone_move_family_without_holder when every adult who
     *                         stays holds a family of their own, phone_move_heir_switched_off when one who does not is switched off
     */
    private function settle(User $staff, User $account, Person $own, FamilyGroup $group, CarbonImmutable $since, CarbonImmutable $at): void
    {
        $leaving = $this->leaving($group->id, $account->id, $since);
        $live = FamilyMember::query()->where('family_group_id', $group->id)->whereNull('left_at');
        $staying = (clone $live)->whereIn('member_role', self::ADULTS)->whereNotIn('id', $leaving->pluck('id')->all())->where('person_id', '<>', $own->id);
        if ($staying->exists()) {
            $free = $staying->whereNotIn('person_id', FamilyMember::query()->select('person_id')->where('member_role', 'holder')->whereNull('left_at'));
            $heir = (clone $free)->whereIn('person_id', Person::query()->open()->select('persons.id'))
                ->orderByDesc('can_manage_dependants')->orderBy('joined_at')->orderBy('id')->first()
                ?? throw new AccountsProblem($free->exists() ? self::HEIR_OFF : 'phone_move_family_without_holder', 409);
            (clone $live)->where('member_role', 'holder')->update(['member_role' => 'adult', 'updated_at' => $at->format(self::TIME)]);
            $heir->forceFill(['member_role' => 'holder', 'can_manage_dependants' => true, 'updated_at' => $at])->save();
            $this->pointAt($group, $heir, $at);
            AccountNotices::sendAfterCommit(User::query()->findOrFail((string) Person::query()->whereKey($heir->person_id)->value('user_id')), 'accounts.holder_transferred', ['family' => $group->name]);
            $this->takeOut($staff, $group, $leaving, $at);
            $this->invitations->endFamilyAdults($group->id);

            return;
        }

        foreach ((clone $live)->where('member_role', 'dependant')->orderBy('id')->get() as $row) {
            $row->forceFill(['left_at' => $at, 'updated_at' => $at])->save();
            $person = Person::query()->findOrFail($row->person_id);
            $person->forceFill(['deleted_at' => $at, 'updated_at' => $at])->save();
            $this->audit->audit('dependant.removed', $person, before: ['deleted_at' => null],
                after: ['deleted_at' => $at->toIso8601ZuluString('microsecond'), 'family_group_id' => $group->id], reason: GrantsSinceMove::REASON);
        }
        $this->takeOut($staff, $group, $leaving, $at);
        $mine = (clone $live)->where('person_id', $own->id)->first();
        if ($mine !== null) {
            $this->leave($mine, $at, 'family_member.left');
        }
        $this->families->syncRoles($group->id, $account);
        $this->invitations->endFamilyAdults($group->id);
    }

    private function pointAt(FamilyGroup $group, FamilyMember $holder, CarbonImmutable $at): void
    {
        $before = $group->holder_member_id;
        $group->forceFill(['holder_member_id' => $holder->id, 'updated_at' => $at])->save();
        $this->audit->audit('family_group.holder_transferred', $group, before: ['holder_member_id' => $before], after: ['holder_member_id' => $holder->id], reason: GrantsSinceMove::REASON);
    }

    private function personOf(string $userId): ?Person
    {
        return Person::query()->where('user_id', $userId)->whereNull('deleted_at')->whereNull('erased_at')->first();
    }

    /** @return list<string> every family the account is an adult of, or was since the move, in id order */
    private function groupIds(Person $own, CarbonImmutable $since): array
    {
        return array_values(FamilyMember::query()->where('person_id', $own->id)->whereIn('member_role', self::ADULTS)
            ->where(fn (Builder $when) => $when->whereNull('left_at')->orWhere('left_at', '>=', $since->format(self::TIME)))
            ->orderBy('family_group_id')->distinct()->pluck('family_group_id')->map(strval(...))->all());
    }

    /** @return Builder<FamilyMember> */
    private function rowsOf(string $groupId, string $personId): Builder
    {
        return FamilyMember::query()->where('family_group_id', $groupId)->where('person_id', $personId)->whereIn('member_role', self::ADULTS);
    }
}
