<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an advice template of a fresh doctor, never used yet.
 *
 * @extends Factory<DoctorTemplate>
 */
final class DoctorTemplateFactory extends Factory
{
    protected $model = DoctorTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'kind' => 'advice',
            'name' => 'Template '.fake()->unique()->numerify('#####'),
            'body' => ['advice_bn' => 'প্রচুর পানি পান করুন।', 'advice_en' => 'Drink plenty of water.'],
            'use_count' => 0,
        ];
    }
}
