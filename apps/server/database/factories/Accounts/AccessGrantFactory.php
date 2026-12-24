<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a family adult (user) may see the person's profile, open-ended.
 *
 * @extends Factory<AccessGrant>
 */
final class AccessGrantFactory extends Factory
{
    protected $model = AccessGrant::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'grantee_type' => 'user',
            'grantee_id' => User::factory(),
            'scope' => 'profile',
            'valid_from' => CarbonImmutable::now(),
            'granted_by' => User::factory(),
            // plan-WP-08 decision 17: a doctor grantee is a doctor share; a user grantee a family share unless stated.
            'source' => fn (array $attributes): string => $attributes['grantee_type'] === 'doctor' ? 'doctor_share' : 'family_share',
        ];
    }

    /** A time-limited share with a doctor (doctors.id; the doctors table is M03, so any id here). */
    public function doctorShare(): static
    {
        return $this->state(fn (array $attributes) => [
            'grantee_type' => 'doctor',
            'grantee_id' => (string) Str::uuid7(),
            'scope' => 'vault_all',
            'valid_until' => CarbonImmutable::now()->addDays(7),
        ]);
    }
}
