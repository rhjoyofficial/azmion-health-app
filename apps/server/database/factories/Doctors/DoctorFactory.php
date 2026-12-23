<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A sample doctor (FR-FND-11): a 'doctor' login, BMDC number starting SAMPLE-, approved and bookable.
 *
 * @extends Factory<Doctor>
 */
final class DoctorFactory extends Factory
{
    protected $model = Doctor::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->kind('doctor')->sample(),
            'full_name' => fake()->name(),
            'title' => 'Dr.',
            'bmdc_number' => 'SAMPLE-'.fake()->unique()->numerify('########'),
            'sex' => fake()->randomElement(['female', 'male']),
            'languages' => ['bn', 'en'],
            'status' => 'approved',
            // The database lets only an approved doctor with a registration end date be bookable (plan-WP-11 decision 24).
            'is_bookable' => fn (array $attributes): bool => $attributes['status'] === 'approved',
            'credentials_valid_until' => fn (array $attributes): ?string => $attributes['is_bookable'] === true
                ? app(Clock::class)->now()->addYears(5)->toDateString()
                : null,
            // Whoever sent an application has the day of it (doctors_applied_submitted_check).
            'submitted_at' => fn (array $attributes): ?CarbonImmutable => in_array($attributes['status'], ['applied', 'under_review', 'changes_requested', 'rejected'], true)
                ? app(Clock::class)->now()
                : null,
            'is_sample' => true,
        ];
    }

    /** A doctor who applied and is not yet reviewed (not bookable). */
    public function applied(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'applied', 'is_bookable' => false]);
    }
}
