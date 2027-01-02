<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Models\OtpCode;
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
            // The code this session was opened with: made for it, used up, sent to the number of the session.
            'phone_hash' => random_bytes(32),
            'code_id' => fn (array $attributes): string => OtpCode::factory()->create([
                'purpose' => 'assist_session', 'audience' => 'staff', 'phone_hash' => $attributes['phone_hash'], 'consumed_at' => CarbonImmutable::now(),
                'asked_by_user_id' => $attributes['health_worker_user_id'],
            ])->id,
            'code_verified_at' => CarbonImmutable::now(),
            'booking_id' => null,
            'consult_id' => null,
            'status' => 'open',
            'expires_at' => CarbonImmutable::now()->addHours(4),
            'closed_at' => null,
            'closed_by' => null,
        ];
    }

    /** The worker registered the patient in person: no code to verify. */
    public function registeredHere(): static
    {
        return $this->state(fn (array $attributes) => ['opened_by' => 'registered_here', 'code_id' => null, 'code_verified_at' => null]);
    }

    /** A session that has ended. */
    public function closed(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'worker']);
    }
}
