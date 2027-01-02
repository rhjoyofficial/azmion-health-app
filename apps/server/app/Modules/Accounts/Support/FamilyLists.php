<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The family page and the app's family list (plan-WP-08 decisions 11 to 14 and 49): the groups the viewer is a live
 * holder or adult of, with the names of the members, in a fixed number of queries whatever the number of groups. Beside
 * PeopleLists the only list reader of `family_members`. It lists; who may do what is asked again by each Action.
 */
final class FamilyLists
{
    /** A page shows the held group and the newest others; nobody is an adult of so many families that this cuts one off. */
    private const int GROUPS_ON_PAGE = 50;

    public function __construct(
        private readonly PeopleLists $people,
        private readonly ConsentStatus $consent,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly BirthDate $births,
    ) {}

    public function holdsGroup(User $viewer): bool
    {
        return $this->heldGroup($viewer) !== null;
    }

    public function heldGroup(User $viewer): ?FamilyGroup
    {
        return $this->groupsOf($viewer)->where('me.member_role', 'holder')->first();
    }

    /** @return list<array<string, mixed>> FamilyGroupView of types/accounts-pages.d.ts, the held group first */
    public function forPage(User $viewer): array
    {
        $groups = $this->groupsOf($viewer)->orderByRaw("(me.member_role = 'holder') DESC")->orderByDesc('me.joined_at')->orderByDesc('family_groups.id')
            ->limit(self::GROUPS_ON_PAGE)->get();
        $ids = array_values($groups->map(fn (FamilyGroup $group): string => $group->id)->all());
        $members = $this->members($viewer, $ids);
        $everybody = array_values($members->flatten(1)->pluck('person_id')->unique()->all());
        $openable = array_flip($this->people->openable($viewer, $everybody));
        $readable = array_flip($this->people->openable($viewer, $everybody, Scope::VaultAll));
        $pending = $this->pending($ids);
        $removed = $this->removed($viewer, $ids);
        // Only a dependant can be kept from here: a switched-off adult keeps the own account at the sign-in gate.
        $waits = SwitchedOff::requestsOf(array_values($members->flatten(1)
            ->filter(fn (object $row): bool => data_get($row, 'is_off') && data_get($row, 'member_role') === 'dependant')->pluck('person_id')->unique()->all()));
        $managed = $groups->filter(fn (FamilyGroup $group): bool => (bool) $group->getAttribute('my_manages'))->pluck('id')->all();
        // Whose consent is due (decision 50), asked once for the page and only for the dependants this viewer manages.
        $due = array_flip($this->consent->dueAmong(array_values($members->only($managed)->flatten(1)
            ->filter(fn (object $row): bool => data_get($row, 'member_role') === 'dependant' && ! data_get($row, 'is_off'))
            ->map(fn (object $row): string => (string) data_get($row, 'person_id'))->unique()->all())));

        return array_values($groups->map(fn (FamilyGroup $group): array => $this->view(
            $group, $members->get($group->id, collect()), $openable, $readable, $waits, $due, $pending->get($group->id, collect()), $removed->get($group->id, collect()),
        ))->all());
    }

    /**
     * GET /families/mine (spec/05), one page at a time.
     *
     * @return Paginated<array<string, mixed>>
     */
    public function forApi(User $viewer, ListQuery $list): Paginated
    {
        $ids = [];
        $page = $list->defaultSort('-created_at')->pages($this->groupsOf($viewer))->through(function (FamilyGroup $group) use (&$ids): FamilyGroup {
            $ids[] = $group->id;

            return $group;
        });
        $members = $this->members($viewer, $ids);
        $pending = $this->pending($ids);

        return $page->through(fn (FamilyGroup $group): array => $this->apiRow($group, $members->get($group->id, collect()), $pending->get($group->id, collect())->count()));
    }

    /**
     * @param  Collection<int, \stdClass>  $members
     * @return array<string, mixed>
     */
    private function apiRow(FamilyGroup $group, Collection $members, int $pending): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'role' => (string) $group->getAttribute('my_role'),
            'can_manage_dependants' => (bool) $group->getAttribute('my_manages'),
            'max_members' => $group->max_members_snapshot,
            'member_count' => $members->count() + $pending,
            'members' => array_values($members->map(fn (object $row): array => [
                'id' => data_get($row, 'id'), 'person_id' => data_get($row, 'person_id'), 'name' => data_get($row, 'display_name'),
                'role' => data_get($row, 'member_role'), 'relationship' => data_get($row, 'relationship'),
                'joined_at' => PeopleLists::iso(data_get($row, 'joined_at')), 'in_use' => ! data_get($row, 'is_off'),
                // For the names beside the yes for a grown-up dependant (FamilySight).
                'sees_dependants' => (bool) data_get($row, 'can_manage_dependants'),
                'grown_up' => data_get($row, 'member_role') === 'dependant' && is_string(data_get($row, 'birth_date')) && $this->births->hasOwnAccountAge(CarbonImmutable::parse(data_get($row, 'birth_date'), 'UTC')),
            ])->all()),
        ];
    }

    /** @return Builder<FamilyGroup> with my_member_id, my_role and my_manages of the viewer's live adult row */
    private function groupsOf(User $viewer): Builder
    {
        return FamilyGroup::query()->select('family_groups.*')
            ->addSelect(['me.id as my_member_id', 'me.member_role as my_role', 'me.can_manage_dependants as my_manages'])
            ->join('family_members as me', 'me.family_group_id', '=', 'family_groups.id')
            ->join('persons as mine', 'mine.id', '=', 'me.person_id')
            ->where('mine.user_id', $viewer->id)->whereRaw(SwitchedOff::openSql('mine'))
            ->whereNull('me.left_at')->whereIn('me.member_role', ['holder', 'adult']);
    }

    /**
     * @param  list<string>  $groupIds
     * @return Collection<array-key, Collection<int, \stdClass>> the live members of each group: holder, adults, dependants, each by name;
     *                                                           `relationship` only where the viewer wrote it
     */
    private function members(User $viewer, array $groupIds): Collection
    {
        return DB::table('family_members as m')->join('persons as p', 'p.id', '=', 'm.person_id')
            ->whereIn('m.family_group_id', $groupIds)->whereNull('m.left_at')
            ->orderByRaw("array_position(ARRAY['holder','adult','dependant'], m.member_role)")->orderBy('p.display_name')->orderBy('m.id')
            ->selectRaw(...RelationWord::sql('m', 'p', $viewer->id))
            ->addSelect(['m.id', 'm.family_group_id', 'm.person_id', 'm.member_role', 'm.joined_at', 'm.can_manage_dependants', 'p.birth_date', 'p.display_name', 'p.own_account_offer_at', DB::raw(SwitchedOff::sql('p.id').' AS is_off')])
            ->get()->groupBy('family_group_id');
    }

    /**
     * @param  list<string>  $groupIds
     * @return Collection<array-key, Collection<int, AccountInvitation>> the waiting family invitations of each group
     */
    private function pending(array $groupIds): Collection
    {
        return AccountInvitation::query()->whereIn('family_group_id', $groupIds)->where('kind', 'family_adult')->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->orderBy('created_at')->orderBy('id')->get()->toBase()->groupBy('family_group_id');
    }

    /**
     * @param  list<string>  $groupIds
     * @return Collection<array-key, Collection<int, \stdClass>> the dependants the viewer can bring back, under the group each was removed from (decision 49);
     *                                                           without a viewer every one of them: the staff look-up only (decision 36), which has no family member who looks
     */
    public function removed(?User $viewer, array $groupIds): Collection
    {
        return DB::table('family_members as m')->join('persons as p', 'p.id', '=', 'm.person_id')
            ->whereIn('m.family_group_id', $groupIds)->where('m.member_role', 'dependant')
            ->whereRaw("m.left_at = (SELECT max(l.left_at) FROM family_members l WHERE l.person_id = m.person_id AND l.member_role = 'dependant')")
            ->when($viewer !== null, fn (QueryBuilder $rows) => $rows->whereRaw(FormerFamily::sql('p.id', '?'), [$viewer->id]))
            ->whereNotNull('p.deleted_at')->whereNull('p.erased_at')
            ->where('p.deleted_at', '>', $this->clock->now()->subDays($this->restoreDays())->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('p.deleted_at')->orderBy('p.id')
            ->distinct()->get(['m.family_group_id', 'm.person_id', 'p.id', 'p.display_name', 'p.deleted_at'])->groupBy('family_group_id');
    }

    private function restoreDays(): int
    {
        return $this->settings->int('accounts.dependant_restore_days');
    }

    /**
     * @param  Collection<int, \stdClass>  $members
     * @param  array<string, int>  $openable
     * @param  array<string, int>  $readable  whose health records the viewer may read
     * @param  array<string, DataRightsRequest>  $waits
     * @param  array<string, int>  $due
     * @param  Collection<int, AccountInvitation>  $pending
     * @param  Collection<int, \stdClass>  $removed
     * @return array<string, mixed>
     */
    private function view(FamilyGroup $group, Collection $members, array $openable, array $readable, array $waits, array $due, Collection $pending, Collection $removed): array
    {
        $holds = $group->getAttribute('my_role') === 'holder';
        $manages = (bool) $group->getAttribute('my_manages');
        $count = $members->count() + $pending->count();
        $full = $count >= $group->max_members_snapshot;
        $base = "/app/family/{$group->id}";
        $myId = (string) $group->getAttribute('my_member_id');
        [$dependants, $grown] = $members->partition(fn (object $row): bool => data_get($row, 'member_role') === 'dependant');
        // A switched-off adult can keep nobody (the last-adult rule of migration 003090 counts the same way).
        $lastAdult = $dependants->isNotEmpty() && $grown->filter(fn (object $row): bool => ! data_get($row, 'is_off'))->count() === 1;

        return [
            'groupId' => $group->id,
            'name' => $group->name,
            'viewerRole' => $holds ? 'holder' : 'adult',
            'canManageDependants' => $manages,
            'maxMembers' => $group->max_members_snapshot,
            'memberCount' => $count,
            'members' => array_values($members->map(fn (object $row): array => $this->member($row, $base, $myId, $holds, $manages, $openable, $readable, $waits, $due))->all()),
            'pendingInvitations' => $holds ? array_values($pending->map(fn (AccountInvitation $row): array => self::sentInvitation($row))->all()) : [],
            'removed' => $manages ? array_values($removed->map(fn (object $row): array => $this->removedRow($row, $base))->all()) : [],
            'lastAdultWithDependants' => $lastAdult,
            'actions' => [
                'leave' => $lastAdult ? null : "{$base}/members/{$myId}",
                'addDependant' => $manages && ! $full ? "{$base}/dependants/new" : null,
                'inviteAdult' => $holds && ! $full ? '/app/family/invite' : null,
            ],
        ];
    }

    /**
     * @param  array<string, int>  $openable
     * @param  array<string, int>  $readable
     * @param  array<string, DataRightsRequest>  $waits
     * @param  array<string, int>  $due
     * @return array<string, mixed>
     */
    private function member(object $row, string $base, string $myId, bool $holds, bool $manages, array $openable, array $readable, array $waits, array $due): array
    {
        $id = (string) data_get($row, 'id');
        $personId = (string) data_get($row, 'person_id');
        $role = (string) data_get($row, 'member_role');
        $isMe = $id === $myId;
        // The row stays, with the name and "Not in use now": no link, and no reason (decision 51).
        $off = (bool) data_get($row, 'is_off');
        $wait = $manages ? ($waits[$personId] ?? null) : null;
        $waiting = DependantOffers::of($personId, viewerManages: $role === 'dependant' && $manages && ! $off, consentDue: isset($due[$personId]),
            ownAccountOffered: data_get($row, 'own_account_offer_at') !== null);

        return [
            'memberId' => $id,
            'personId' => $personId,
            'name' => (string) data_get($row, 'display_name'),
            'role' => $role,
            'relationship' => data_get($row, 'relationship'),
            'joinedAt' => PeopleLists::iso(data_get($row, 'joined_at')),
            'isMe' => $isMe,
            'notInUse' => $off,
            'keep' => $wait === null ? null : ['url' => "/app/data-requests/{$wait->id}/keep", 'until' => PeopleLists::iso($wait->erase_after)],
            'consentNeeded' => $waiting['consentNeeded'],
            'ownAccountOffered' => $waiting['ownAccountOffered'],
            'url' => ! $off && ($isMe || isset($openable[$personId])) ? "/app/people/{$personId}" : null,
            'vaultUrl' => isset($readable[$personId]) ? "/app/people/{$personId}/vault" : null,
            'consentUrl' => $waiting['consentUrl'],
            'removeUrl' => match (true) {
                $role === 'dependant' => $manages && ! $off ? "{$base}/dependants/{$personId}" : null,
                default => $holds && ! $isMe ? "{$base}/members/{$id}" : null,
            },
            'makeHolderUrl' => $holds && $role === 'adult' && ! $off ? "{$base}/holder" : null,
        ];
    }

    /** @return list<array<string, mixed>> SentInvitationRow, the waiting invitations of a group the viewer holds */
    public function waitingInvitations(string $groupId): array
    {
        return array_values($this->pending([$groupId])->flatten(1)->map(fn (AccountInvitation $row): array => self::sentInvitation($row))->all());
    }

    /** @return array<string, mixed> SentInvitationRow */
    public static function sentInvitation(AccountInvitation $row): array
    {
        return [
            'invitationId' => $row->id,
            'phoneMasked' => '*******'.$row->phone_last3,
            'relationship' => $row->relationship,
            'sentAt' => PeopleLists::iso($row->created_at),
            'expiresAt' => PeopleLists::iso($row->expires_at),
            'cancelUrl' => "/app/family/{$row->family_group_id}/invitations/{$row->id}",
        ];
    }

    /** @return array<string, mixed> RemovedDependantRow */
    private function removedRow(object $row, string $base): array
    {
        $removedAt = CarbonImmutable::parse((string) data_get($row, 'deleted_at'));
        $personId = (string) data_get($row, 'person_id');

        return [
            'personId' => $personId,
            'name' => (string) data_get($row, 'display_name'),
            'removedAt' => PeopleLists::iso($removedAt),
            'restoreUntil' => DhakaTime::date($removedAt->addDays($this->restoreDays())),
            'restoreUrl' => "{$base}/dependants/{$personId}/restore",
        ];
    }
}
