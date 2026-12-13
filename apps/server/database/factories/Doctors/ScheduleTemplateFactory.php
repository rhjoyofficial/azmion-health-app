<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Monday 09:00 to 13:00 Dhaka time, 15-minute slots, video and audio.
 *
 * @extends Factory<ScheduleTemplate>
 */
final class ScheduleTemplateFactory extends Factory
{
    protected $model = ScheduleTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'weekday' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_minutes' => 15,
            'modes' => ['video', 'audio'],
            'speciality_id' => null,
            'valid_from' => '2026-01-01',
            'valid_to' => null,
        ];
    }
}
