<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: an adult member who may manage dependants. Add an adult or holder before a dependant: the database
 * refuses a group with active dependants and no active adult.
 *
 * @extends Factory<FamilyMember>
 */
final class FamilyMemberFactory extends Factory
{
    protected $model = FamilyMember::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'family_group_id' => FamilyGroup::factory(),
            'person_id' => Person::factory(),
            'member_role' => 'adult',
            'can_manage_dependants' => true,
            'joined_at' => CarbonImmutable::now(),
        ];
    }

    /** The group's holder: the group is pointed at this row (holder_member_id), and takes its login as holder_user_id. */
    public function holder(): static
    {
        return $this->state(fn (array $attributes) => ['member_role' => 'holder', 'can_manage_dependants' => true])
            ->afterCreating(function (FamilyMember $member): void {
                DB::table('family_groups')->where('id', $member->family_group_id)->update(['holder_member_id' => $member->id]);
            });
    }

    public function adult(): static
    {
        return $this->state(fn (array $attributes) => ['member_role' => 'adult', 'can_manage_dependants' => true]);
    }

    /** A child without a login. */
    public function dependant(): static
    {
        return $this->state(fn (array $attributes) => [
            'person_id' => Person::factory()->dependant(),
            'member_role' => 'dependant',
            'relationship' => 'son',
            'can_manage_dependants' => false,
        ]);
    }
}
