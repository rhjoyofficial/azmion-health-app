<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an adult with a patient login, who created the profile.
 *
 * @extends Factory<Person>
 */
final class PersonFactory extends Factory
{
    protected $model = Person::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'display_name' => fake()->name(),
            'birth_date' => fake()->dateTimeBetween('-70 years', '-18 years')->format('Y-m-d'),
            'sex' => fake()->randomElement(['female', 'male']),
            'preferred_language' => 'bn',
            'completeness_pct' => 40,
            // The adult creates their own profile; a dependant's creator is set below.
            'created_by' => fn (array $attributes) => $attributes['user_id'] ?? User::factory(),
            'is_sample' => true,
        ];
    }

    /** A child profile without a login, created by a parent's login. */
    public function dependant(): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => null,
            'birth_date' => fake()->dateTimeBetween('-15 years', '-1 year')->format('Y-m-d'),
        ]);
    }
}
