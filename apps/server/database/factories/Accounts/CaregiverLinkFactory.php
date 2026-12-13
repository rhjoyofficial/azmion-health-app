<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<CaregiverLink>
 */
final class CaregiverLinkFactory extends Factory
{
    protected $model = CaregiverLink::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'caregiver_user_id' => User::factory(),
            'status' => 'invited',
            'invite_code_hash' => Hash::make('123456'),
            'invited_by' => User::factory(),
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'active',
            'invite_code_hash' => null,
            'accepted_at' => CarbonImmutable::now(),
        ]);
    }
}
