<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;

/**
 * Which relations to the holder of a family the two ages allow. A parent or grandparent is older than the holder, a child or grandchild is
 * younger, and a husband or wife has the age of an own account. A sibling and "other" fit every age.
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
