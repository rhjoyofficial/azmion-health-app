<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingStatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first row of a new booking (no from_status, now pending payment).
 *
 * @extends Factory<BookingStatusHistory>
 */
final class BookingStatusHistoryFactory extends Factory
{
    protected $model = BookingStatusHistory::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'from_status' => null,
            'to_status' => 'pending_payment',
            'changed_by' => null,
            'reason' => null,
            'changed_at' => CarbonImmutable::now(),
        ];
    }
}
