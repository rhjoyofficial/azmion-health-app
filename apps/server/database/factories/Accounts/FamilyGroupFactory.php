<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A group points at its holder member row (plan-WP-08 decision 12: holder_member_id, a deferred FK). The group is
 * written first with a placeholder id; FamilyMemberFactory::holder() then points the group at the new holder row, and
 * the database derives holder_user_id from that row's login. A group made here with no holder row is fine inside a
 * test transaction that never commits, but SET CONSTRAINTS ALL IMMEDIATE (or a commit) refuses it.
 *
 * @extends Factory<FamilyGroup>
 */
final class FamilyGroupFactory extends Factory
{
    protected $model = FamilyGroup::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->lastName().' family',
            'holder_user_id' => User::factory(),
            'holder_member_id' => fn (): string => (string) Str::uuid7(),
            'max_members_snapshot' => 6,
        ];
    }
}
