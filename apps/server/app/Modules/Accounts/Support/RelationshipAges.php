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
 */
final readonly class RelationshipAges
{
    public function __construct(private BirthDate $birthDate) {}

    /** @return list<Relationship> in the order of the enum */
    public function allowed(CarbonImmutable $birth, string $holderPersonId): array
    {
        $holder = Person::query()->whereKey($holderPersonId)->first(['id', 'birth_date'])?->birth_date;

        return array_values(array_filter(Relationship::cases(), fn (Relationship $one): bool => $this->fits($one, $birth->format('Y-m-d'), $holder?->format('Y-m-d'))));
    }

    /**
     * The new birth date of somebody against every family they are in, as the dependant or as the holder. Ask it under the locks of those
     * families (AccessLock), so that two corrections of one family never pass each other. A relation that did not fit before holds nobody
     * up: nobody can change it afterwards, and the date may be the part that is put right.
     *
     * @throws AccountsProblem relationship_age, on the field of the date
     */
    public function assertStillFits(Person $person, CarbonImmutable $birth): void
    {
        $new = $birth->format('Y-m-d');
        $pairs = DB::table('family_members as d')->join('persons as dp', 'dp.id', '=', 'd.person_id')
            ->join('family_members as h', 'h.family_group_id', '=', 'd.family_group_id')->join('persons as hp', 'hp.id', '=', 'h.person_id')
            ->where('d.member_role', 'dependant')->whereNull('d.left_at')->whereNull('dp.deleted_at')->where('h.member_role', 'holder')->whereNull('h.left_at')
            ->where(fn (Builder $query) => $query->where('d.person_id', $person->id)->orWhere('h.person_id', $person->id))
            ->get(['d.person_id', 'd.relationship', 'dp.birth_date as birth', 'hp.birth_date as holder']);

        foreach ($pairs as $pair) {
            $relationship = Relationship::from((string) $pair->relationship);
            $holder = $pair->holder === null ? null : (string) $pair->holder;
            $isDependant = $pair->person_id === $person->id;
            if (! $isDependant && $pair->birth === null) {
                continue;
            }
            $fitted = $pair->birth === null || $this->fits($relationship, (string) $pair->birth, $holder);
            if ($fitted && ! $this->fits($relationship, $isDependant ? $new : (string) $pair->birth, $isDependant ? $holder : $new)) {
                throw new AccountsProblem('relationship_age', 422, 'birth_date');
            }
        }
    }

    private function fits(Relationship $relationship, string $birth, ?string $holder): bool
    {
        return match ($relationship) {
            Relationship::Father, Relationship::Mother, Relationship::Grandparent => $holder === null || $birth < $holder,
            Relationship::Son, Relationship::Daughter, Relationship::Grandchild => $holder === null || $birth > $holder,
            Relationship::Spouse => $this->birthDate->hasOwnAccountAge(CarbonImmutable::parse($birth, 'UTC')),
            Relationship::Sibling, Relationship::Other => true,
        };
    }
}
