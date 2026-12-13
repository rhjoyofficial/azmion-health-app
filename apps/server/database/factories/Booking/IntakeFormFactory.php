<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the answers of a new booking, submitted by the login that booked it.
 *
 * @extends Factory<IntakeForm>
 */
final class IntakeFormFactory extends Factory
{
    protected $model = IntakeForm::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'template_id' => IntakeFormTemplate::factory(),
            'answers_enc' => ['q1' => 'Fever and cough for three days', 'q2' => 'this_week'],
            'submitted_by' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('booked_by_user_id')
                ?? User::factory(),
            'submitted_at' => CarbonImmutable::now(),
        ];
    }
}
