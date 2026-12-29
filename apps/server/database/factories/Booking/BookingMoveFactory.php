<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the patient moved the booking to its time of now, from one day earlier.
 *
 * @extends Factory<BookingMove>
 */
final class BookingMoveFactory extends Factory
{
    protected $model = BookingMove::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => fn () => Booking::factory()->create(['status' => 'confirmed'])->id,
            'to_start' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->first()?->scheduled_start,
            'from_start' => fn (array $attributes) => CarbonImmutable::parse($attributes['to_start'])->subDay(),
            'moved_by' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('booked_by_user_id'),
            'cause' => 'patient',
            'moved_at' => CarbonImmutable::now(),
        ];
    }
}
