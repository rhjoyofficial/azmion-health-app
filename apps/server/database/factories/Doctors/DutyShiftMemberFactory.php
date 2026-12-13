<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DutyShiftMember>
 */
final class DutyShiftMemberFactory extends Factory
{
    protected $model = DutyShiftMember::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'duty_shift_id' => DutyShift::factory(),
            'doctor_id' => Doctor::factory(),
            'role' => 'duty_doctor',
            'availability' => 'off',
        ];
    }

    public function supervisor(): static
    {
        return $this->state(fn (array $attributes) => ['role' => 'supervisor']);
    }
}
