<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Default: a scheduled first video consult on a fresh slot of a fresh sample doctor, booked by the patient's own login,
 * waiting for payment (500 taka) for ten minutes. Pass an existing slot_id and the doctor and start time follow it.
 *
 * A live booking needs a held or booked slot (plan-WP-12 decision 15), so an open slot is held first, as the Actions do. It is
 * not marked as booked and does not name the booking: CalendarFixtures::book() and SlotFactory::booked() do that. A factory
 * may write a booking in any state, which the Actions can only reach step by step, so the row is saved without model events.
 *
 * @extends Factory<Booking>
 */
final class BookingFactory extends Factory
{
    private const array LIVE = ['pending_payment', 'confirmed', 'in_queue', 'assigned', 'in_call', 'completed'];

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
            'pay_by' => fn (array $attributes) => $attributes['status'] === 'pending_payment' ? CarbonImmutable::now()->addMinutes(10) : null,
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

    /** @param  Collection<int, Booking>  $results */
    protected function store(Collection $results): void
    {
        foreach ($results as $booking) {
            if ($booking->slot_id !== null && in_array($booking->status, self::LIVE, true)) {
                DB::table('slots')->where('id', $booking->slot_id)->where('status', 'open')
                    ->update(['status' => 'held', 'hold_expires_at' => $booking->pay_by ?? CarbonImmutable::now()->addMinutes(10)]);
            }
        }

        Booking::withoutEvents(function () use ($results): void {
            parent::store($results);
        });
    }
}
