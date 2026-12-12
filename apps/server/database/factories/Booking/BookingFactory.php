<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a scheduled first video consult on a fresh open slot of a fresh sample doctor, booked by the patient's
 * own login, waiting for payment (500 taka). Pass an existing slot_id and the doctor and start time follow it.
 * The slot itself is not touched (holding and booking it is the booking Action's work, WP-12).
 *
 * @extends Factory<Booking>
 */
final class BookingFactory extends Factory
{
    protected $model = Booking::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'BK-2026-'.fake()->unique()->numerify('######'),
            'person_id' => Person::factory(),
            'booked_by_user_id' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'acting_for' => false,
            'kind' => 'scheduled',
            'mode' => 'video',
            'label' => 'first',
            'speciality_id' => Speciality::factory(),
            'slot_id' => Slot::factory(),
            'doctor_id' => fn (array $attributes) => $attributes['slot_id'] === null
                ? null
                : Slot::query()->whereKey($attributes['slot_id'])->value('doctor_id'),
            'scheduled_start' => fn (array $attributes) => $attributes['slot_id'] === null
                ? null
                : Slot::query()->whereKey($attributes['slot_id'])->first()?->starts_at,
            'status' => 'pending_payment',
            'fee_taka' => 500,
        ];
    }

    /** An instant consult waiting in the queue: no slot, no doctor yet. */
    public function instant(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => 'instant',
            'status' => 'in_queue',
            'slot_id' => null,
            'doctor_id' => null,
            'scheduled_start' => null,
        ]);
    }
}
