<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an instant booking waiting in the queue of its speciality, with 15 minutes left before it times out.
 *
 * @extends Factory<QueueEntry>
 */
final class QueueEntryFactory extends Factory
{
    protected $model = QueueEntry::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $entered = CarbonImmutable::now();

        return [
            'booking_id' => Booking::factory()->instant(),
            'duty_shift_id' => null,
            'speciality_id' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('speciality_id'),
            'entered_at' => $entered,
            'priority' => 0,
            'status' => 'waiting',
            'offered_doctor_id' => null,
            'offer_expires_at' => null,
            'declined_doctor_ids' => [],
            'assigned_doctor_id' => null,
            'assigned_at' => null,
            'max_wait_until' => $entered->addMinutes(15),
            'refund_id' => null,
            'estimated_wait_s' => null,
            'assigned_how' => null,
        ];
    }
}
