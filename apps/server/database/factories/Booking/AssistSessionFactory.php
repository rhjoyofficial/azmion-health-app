<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open session a health worker (a staff login) opened with the patient's verified code, for 4 hours.
 *
 * @extends Factory<AssistSession>
 */
final class AssistSessionFactory extends Factory
{
    protected $model = AssistSession::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'health_worker_user_id' => User::factory()->kind('staff'),
            'person_id' => Person::factory(),
            'opened_by' => 'lookup_code',
            'code_verified_at' => CarbonImmutable::now(),
            'booking_id' => null,
            'consult_id' => null,
            'status' => 'open',
            'expires_at' => CarbonImmutable::now()->addHours(4),
            'closed_at' => null,
        ];
    }

    /** The worker registered the patient in person: no code to verify. */
    public function registeredHere(): static
    {
        return $this->state(fn (array $attributes) => ['opened_by' => 'registered_here', 'code_verified_at' => null]);
    }

    /** A session that has ended. */
    public function closed(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'closed', 'closed_at' => CarbonImmutable::now()]);
    }
}
