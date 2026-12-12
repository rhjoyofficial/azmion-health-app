<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A planned instant-GP shift of four hours, tomorrow.
 *
 * @extends Factory<DutyShift>
 */
final class DutyShiftFactory extends Factory
{
    protected $model = DutyShift::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $start = CarbonImmutable::now()->addDay()->setTime(9, 0);

        return [
            'kind' => 'instant_gp',
            'speciality_id' => null,
            'starts_at' => $start,
            'ends_at' => $start->addHours(4),
            'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
            'status' => 'planned',
            'created_by' => User::factory()->kind('staff'),
        ];
    }
}
