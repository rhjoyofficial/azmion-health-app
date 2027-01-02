<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who sees whom in a family (RL-04): every adult of it who looks after the dependants reads and manages the health record of each one, also of
 * a grown-up who cannot say so themselves. So whoever speaks for a grown-up dependant reads the names first and says that the person agreed to
 * them too. The form sends back the rows it showed; a family that changed meanwhile is shown again.
 *
 * In `Shown` the id is the row in the family, the one the page sends back.
 *
 * @phpstan-type Shown list<array{id: string, personId: string, name: string}>
 */
final readonly class FamilySight
{
    public function __construct(private BirthDate $births) {}

    /** @return Shown the other adults of the family who will see and manage a dependant of it */
    public function others(User $actor, ?string $groupId): array
    {
        return $groupId === null ? [] : self::rows(self::living($groupId)->whereIn('m.member_role', ['holder', 'adult'])->where('m.can_manage_dependants', true)
            ->where(fn (Builder $query) => $query->whereNull('p.user_id')->orWhere('p.user_id', '<>', $actor->id)));
    }

    /** @return Shown the same for a dependant who is in a family already */
    public function othersOf(User $actor, string $personId): array
    {
        $groupId = DB::table('family_members')->where('person_id', $personId)->where('member_role', 'dependant')->whereNull('left_at')->value('family_group_id');

        return $this->others($actor, is_string($groupId) ? $groupId : null);
    }

    /** @return Shown the dependants at or over the own-account age: a new adult will see them, and they must have agreed */
    public function grownDependants(?string $groupId): array
    {
        return $groupId === null ? [] : self::rows(self::living($groupId)->where('m.member_role', 'dependant')->whereNotNull('p.birth_date'),
            fn (string $birth): bool => $this->births->hasOwnAccountAge(CarbonImmutable::parse($birth, 'UTC')));
    }

    /**
     * @param  Shown  $people
     * @return list<array{id: string, name: string}> for a page
     */
    public static function named(array $people): array
    {
        return array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name']], $people);
    }

    /**
     * Were these the names on the page? Where a family is being written to, ask it under its lock.
     *
     * @param  Shown  $people
     * @param  list<string>  $shown  the rows the page sent back
     * @return list<string> the person of each, for the audit line of the yes
     *
     * @throws AccountsProblem family_changed
     */
    public static function assertShown(array $people, array $shown, string $field): array
    {
        $ids = array_column($people, 'id');
        if (count($ids) !== count($shown) || array_diff($ids, array_map(strtolower(...), $shown)) !== []) {
            throw new AccountsProblem('family_changed', 409, $field);
        }

        return array_column($people, 'personId');
    }

    private static function living(string $groupId): Builder
    {
        return DB::table('family_members as m')->join('persons as p', 'p.id', '=', 'm.person_id')->where('m.family_group_id', $groupId)->whereNull('m.left_at')
            ->orderByRaw("array_position(ARRAY['holder','adult','dependant'], m.member_role)")->orderBy('p.display_name')->orderBy('m.id');
    }

    /**
     * @param  (callable(string): bool)|null  $isMeant  by the birth date
     * @return Shown
     */
    private static function rows(Builder $query, ?callable $isMeant = null): array
    {
        $rows = [];
        foreach ($query->get(['m.id', 'm.person_id', 'p.display_name', 'p.birth_date']) as $row) {
            if ($isMeant === null || $isMeant((string) $row->birth_date)) {
                $rows[] = ['id' => (string) $row->id, 'personId' => (string) $row->person_id, 'name' => (string) $row->display_name];
            }
        }

        return $rows;
    }
}
