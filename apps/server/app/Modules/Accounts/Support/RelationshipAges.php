<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which relations to the holder of a family the two ages allow. A parent or grandparent is older than the holder, a child or grandchild is
 * younger, and a husband or wife has the age of an own account. A sibling and "other" fit every age.
 *
 * Asked when a dependant is added (allowed) and again when the birth date of one of the two is corrected (assertStillFits).
 *
 * The answer tells something about the birth date of the holder, and whoever tries one date after the other could find it. So the days are
 * compared only for the holder, who knows their own. For everybody else (another adult of the family, a health worker, operations) only
 * the years are, and the same year fits every relation.
 */
final readonly class RelationshipAges
{
    public function __construct(private BirthDate $birthDate) {}

    /**
     * @param  string|null  $actorId  the login that asks; null: somebody of the staff
     * @return list<Relationship> in the order of the enum
     */
    public function allowed(CarbonImmutable $birth, string $holderPersonId, ?string $actorId): array
    {
        $holder = Person::query()->whereKey($holderPersonId)->first(['id', 'user_id', 'birth_date']);
        $byDay = self::isHolder($holder?->user_id, $actorId);

        return array_values(array_filter(Relationship::cases(), fn (Relationship $one): bool => $this->fits($one, $birth->format('Y-m-d'), $holder?->birth_date?->format('Y-m-d'), $byDay)));
    }

    /**
     * The new birth date of somebody against every family they are in, as the dependant or as the holder. Ask it under the locks of those
     * families (AccessLock), so that two corrections of one family never pass each other. A relation that did not fit before holds nobody
     * up: nobody can change it afterwards, and the date may be the part that is put right. Nor does one that was said of an earlier holder:
     * whoever took the family over came into it with a relation of their own.
     *
     * @param  string|null  $actorId  the login that corrects; null: somebody of the staff
     *
     * @throws AccountsProblem relationship_age, on the field of the date
     */
    public function assertStillFits(Person $person, CarbonImmutable $birth, ?string $actorId): void
    {
        $new = $birth->format('Y-m-d');
        $pairs = DB::table('family_members as d')->join('persons as dp', 'dp.id', '=', 'd.person_id')
            ->join('family_members as h', 'h.family_group_id', '=', 'd.family_group_id')->join('persons as hp', 'hp.id', '=', 'h.person_id')
            ->where('d.member_role', 'dependant')->whereNull('d.left_at')->whereNull('dp.deleted_at')->where('h.member_role', 'holder')->whereNull('h.left_at')
            ->where(fn (Builder $query) => $query->where('d.person_id', $person->id)->orWhere('h.person_id', $person->id))
            ->get(['d.person_id', 'd.relationship', 'dp.birth_date as birth', 'hp.birth_date as holder', 'hp.user_id as holder_login', 'h.relationship as came_as']);

        foreach ($pairs as $pair) {
            $relationship = Relationship::tryFrom((string) $pair->relationship);
            $isDependant = $pair->person_id === $person->id;
            if ($relationship === null || (! $isDependant && $pair->birth === null)) {
                continue;
            }
            $isFounder = $pair->came_as === null;
            $holder = $isFounder && $pair->holder !== null ? (string) $pair->holder : null;
            $byDay = self::isHolder($pair->holder_login, $actorId);
            $fitted = $pair->birth === null || $this->fits($relationship, (string) $pair->birth, $holder, $byDay);
            if ($fitted && ! $this->fits($relationship, $isDependant ? $new : (string) $pair->birth, $isDependant || ! $isFounder ? $holder : $new, $byDay)) {
                throw new AccountsProblem('relationship_age', 422, 'birth_date');
            }
        }
    }

    private static function isHolder(mixed $holderLogin, ?string $actorId): bool
    {
        return $actorId !== null && $holderLogin === $actorId;
    }

    private function fits(Relationship $relationship, string $birth, ?string $holder, bool $byDay): bool
    {
        // Y-m-d sorts as the dates do, and its first four signs as the years do.
        $order = $holder === null ? null : ($byDay ? strcmp($birth, $holder) : strcmp(substr($birth, 0, 4), substr($holder, 0, 4)));

        return match ($relationship) {
            Relationship::Father, Relationship::Mother, Relationship::Grandparent => $order === null || $order < 0 || (! $byDay && $order === 0),
            Relationship::Son, Relationship::Daughter, Relationship::Grandchild => $order === null || $order > 0 || (! $byDay && $order === 0),
            Relationship::Spouse => $this->birthDate->hasOwnAccountAge(CarbonImmutable::parse($birth, 'UTC')),
            Relationship::Sibling, Relationship::Other => true,
        };
    }
}
