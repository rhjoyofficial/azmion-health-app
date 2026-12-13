<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open 15 or 30 minute slot of a new sample doctor, starting on a whole quarter hour in the coming days.
 * Give one doctor several slots with at(): the database refuses overlapping live slots of one doctor.
 *
 * @extends Factory<Slot>
 */
final class SlotFactory extends Factory
{
    protected $model = Slot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $start = CarbonImmutable::now()->addDays(fake()->numberBetween(1, 14))
            ->setTime(fake()->numberBetween(8, 20), fake()->randomElement([0, 15, 30, 45]));

        return [
            'doctor_id' => Doctor::factory(),
            'starts_at' => $start,
            'ends_at' => $start->addMinutes(fake()->randomElement([15, 30])),
            'modes' => ['video', 'audio'],
            'status' => 'open',
            'hold_expires_at' => null,
            'booking_id' => null,
            'generated_from_template_id' => null,
        ];
    }

    /** A slot from $start for $minutes. */
    public function at(DateTimeInterface $start, int $minutes = 15): static
    {
        $from = CarbonImmutable::instance($start);

        return $this->state(fn (array $attributes) => ['starts_at' => $from, 'ends_at' => $from->addMinutes($minutes)]);
    }

    /** Held for a patient for ten minutes. */
    public function held(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'held',
            'hold_expires_at' => CarbonImmutable::now()->addMinutes(10),
        ]);
    }

    /** Booked (booking_id stays NULL here: the bookings table is M04's). */
    public function booked(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'booked']);
    }
}
