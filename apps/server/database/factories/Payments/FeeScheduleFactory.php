<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\FeeSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the 500 taka price of a scheduled video consult of a fresh speciality, valid from 1 Jan 2026 with no end,
 * platform fee from the global setting.
 *
 * @extends Factory<FeeSchedule>
 */
final class FeeScheduleFactory extends Factory
{
    protected $model = FeeSchedule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'speciality_id' => Speciality::factory(),
            'booking_kind' => 'scheduled',
            'mode' => 'video',
            'doctor_id' => null,
            'fee_taka' => 500,
            'platform_fee_bp' => null,
            'valid_from' => CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC'),
            'valid_to' => null,
            'created_by' => User::factory(),
        ];
    }
}
