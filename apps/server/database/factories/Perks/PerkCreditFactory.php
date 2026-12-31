<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\PerkCredit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: a paid basket whose consult ended just now with "enough". The database writes the two days.
 *
 * @extends Factory<PerkCredit>
 */
final class PerkCreditFactory extends Factory
{
    protected $model = PerkCredit::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => function (): string {
                $consult = Consult::factory()->inProgress()->create();
                DB::table('consults')->where('id', $consult->id)->update(['status' => 'ended', 'ended_at' => DB::raw('now()'), 'service_outcome' => 'enough']);
                $booking = Booking::query()->findOrFail($consult->booking_id);

                return (string) Checkout::factory()->paid()->create(['person_id' => $booking->person_id, 'payer_user_id' => $booking->booked_by_user_id, 'purpose_type' => 'booking', 'purpose_id' => $booking->id])->id;
            },
            'user_id' => fn (array $attributes) => Checkout::query()->whereKey($attributes['checkout_id'])->value('payer_user_id'),
            'consult_ended_at' => DB::raw('now()'),
            'ready_at' => DB::raw('now()'),
        ];
    }
}
