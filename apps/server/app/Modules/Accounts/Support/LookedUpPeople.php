<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a look-up of AD-09 finds (plan-WP-08 decisions 36 and 37): the patient account of a number, by the number it has
 * and by the number it left, and the people around it. Every search runs every query, also for a number of nobody, so a
 * miss does the same work as a match. It reads only; Support\StaffLookups writes who was shown.
 */
final class LookedUpPeople
{
    /** The id of nobody: a query with it runs and finds nothing. */
    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly FamilyLists $families,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * The patient account that holds this number; else the one that left it last, inside the reuse block of the number
     * (review RW8D2, H-2: after a wrong move the owner knows only that number). The kind stands in the query itself:
     * another kind is never found first and dropped after (review RW8S3, L1).
     *
     * @return array{0: User|null, 1: string|null} the account, and the id of the move by which it left the number
     */
    public function byPhone(string $phoneHash): array
    {
        $hash = Bytea::literal($phoneHash);
        $holder = User::query()->where('phone_hash', $hash)->where('account_kind', 'patient')->first();
        $since = $this->clock->now()->subDays($this->settings->int('accounts.number_reuse_block_days'));
        $left = User::query()->select('users.*')->addSelect('moves.id as left_by_move')
            ->join('phone_change_requests as moves', 'moves.user_id', '=', 'users.id')
            ->where('moves.old_phone_hash', $hash)->where('moves.status', 'completed')
            ->where('moves.completed_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->where('users.account_kind', 'patient')->where('users.status', '<>', 'erased')
            ->orderByDesc('moves.completed_at')->orderByDesc('moves.id')->first();

        return match (true) {
            $holder !== null => [$holder, null],
            $left !== null => [$left, (string) $left->getAttribute('left_by_move')],
            default => [null, null],
        };
    }

    /**
     * The date and the way of the move by which the account left the number that was searched; both null when it was
     * found by the number it has.
     *
     * @return array{leftNumberAt: string|null, leftNumberBy: string|null}
     */
    public function leftNumber(?string $moveId): array
    {
        $move = $moveId === null ? null : PhoneChangeRequest::query()->find($moveId);

        return $move?->completed_at === null ? ['leftNumberAt' => null, 'leftNumberBy' => null] : [
            'leftNumberAt' => DhakaTime::toDhaka($move->completed_at)->toIso8601String(),
            'leftNumberBy' => $move->method === 'support_check' ? 'support' : 'both_codes',
        ];
    }

    /**
     * Every group the person is in now with its members of now, read-only (R26), and the dependants removed from the
     * groups they manage while they can still be restored (decision 49, the rule of the family page).
     *
     * @return array{families: list<array{groupId: string, name: string, members: list<array{personId: string, name: string, role: string, relationship: string|null, joinedAt: string}>}>,
     *     removedDependants: list<array{personId: string, name: string, removedOn: string}>}
     */
    public function around(?string $personId): array
    {
        $mine = DB::table('family_members')->where('person_id', $personId ?? self::NOBODY)->whereNull('left_at')->pluck('can_manage_dependants', 'family_group_id');

        return ['families' => self::groups(self::ids($mine->keys()->all())), 'removedDependants' => $this->removed(self::ids($mine->filter()->keys()->all()))];
    }

    /**
     * The persons a page made of around() shows, the account's own person not among them.
     *
     * @param  array{families: list<array{members: list<array{personId: string}>}>, removedDependants: list<array{personId: string}>}  $around
     * @return list<string>
     */
    public static function shown(array $around, ?string $ownPersonId): array
    {
        $members = array_merge([], ...array_map(fn (array $family): array => array_column($family['members'], 'personId'), $around['families']));

        return array_values(array_unique(array_diff([...$members, ...array_column($around['removedDependants'], 'personId')], [$ownPersonId])));
    }

    /**
     * The same page with nobody on it whose reading was not written: a person who joined after the search is on the next.
     *
     * @param  array{families: list<array<string, mixed>>, removedDependants: list<array<string, mixed>>}  $around
     * @param  list<string>  $written
     * @return array{families: list<array<string, mixed>>, removedDependants: list<array<string, mixed>>}
     */
    public static function only(array $around, array $written): array
    {
        $keep = fn (array $rows): array => array_values(array_filter($rows, fn (array $row): bool => in_array($row['personId'], $written, true)));

        return [
            'families' => array_map(fn (array $family): array => array_replace($family, ['members' => $keep($family['members'])]), $around['families']),
            'removedDependants' => $keep($around['removedDependants']),
        ];
    }

    /**
     * @param  list<string>  $groupIds
     * @return list<array{groupId: string, name: string, members: list<array{personId: string, name: string, role: string, relationship: string|null, joinedAt: string}>}>
     */
    private static function groups(array $groupIds): array
    {
        $rows = DB::table('family_members')
            ->join('family_groups', 'family_groups.id', '=', 'family_members.family_group_id')
            ->join('persons', 'persons.id', '=', 'family_members.person_id')
            ->whereIn('family_members.family_group_id', $groupIds)->whereNull('family_members.left_at')
            ->orderBy('family_members.family_group_id')
            ->orderByRaw("CASE family_members.member_role WHEN 'holder' THEN 0 WHEN 'adult' THEN 1 ELSE 2 END")
            ->orderBy('family_members.joined_at')->orderBy('family_members.id')
            ->get(['family_groups.id as group_id', 'family_groups.name as group_name', 'persons.id as person_id', 'persons.display_name',
                'family_members.member_role', 'family_members.relationship', 'family_members.joined_at']);

        $families = [];
        foreach ($rows as $row) {
            $families[(string) $row->group_id] ??= ['groupId' => (string) $row->group_id, 'name' => (string) $row->group_name, 'members' => []];
            $families[(string) $row->group_id]['members'][] = [
                'personId' => (string) $row->person_id,
                'name' => (string) $row->display_name,
                'role' => (string) $row->member_role,
                'relationship' => $row->relationship === null ? null : (string) $row->relationship,
                'joinedAt' => DhakaTime::toDhaka(CarbonImmutable::parse((string) $row->joined_at))->toIso8601String(),
            ];
        }

        return array_values($families);
    }

    /**
     * @param  list<string>  $groupIds
     * @return list<array{personId: string, name: string, removedOn: string}> latest first, each person once
     */
    private function removed(array $groupIds): array
    {
        $rows = $this->families->removed(null, $groupIds)->flatten(1)->unique('person_id')->sortBy([['deleted_at', 'desc'], ['person_id', 'asc']]);

        return array_values($rows->map(fn (object $row): array => [
            'personId' => (string) data_get($row, 'person_id'),
            'name' => (string) data_get($row, 'display_name'),
            'removedOn' => DhakaTime::toDhaka(CarbonImmutable::parse((string) data_get($row, 'deleted_at')))->toIso8601String(),
        ])->all());
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @return list<string>
     */
    private static function ids(array $keys): array
    {
        return array_values(array_map(strval(...), $keys));
    }
}
