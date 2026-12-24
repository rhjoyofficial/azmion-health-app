<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One day of leave next week.
 *
 * @extends Factory<ScheduleException>
 */
final class ScheduleExceptionFactory extends Factory
{
    protected $model = ScheduleException::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $start = CarbonImmutable::now()->addWeek()->startOfDay();

        return [
            'doctor_id' => Doctor::factory(),
            'kind' => 'leave',
            'starts_at' => $start,
            'ends_at' => $start->addDay(),
            'note' => null,
            'created_by' => User::factory()->kind('staff'),
        ];
    }
}
