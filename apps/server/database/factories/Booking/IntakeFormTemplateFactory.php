<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: version 1, published, of a fresh speciality, with two questions.
 *
 * @extends Factory<IntakeFormTemplate>
 */
final class IntakeFormTemplateFactory extends Factory
{
    protected $model = IntakeFormTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'speciality_id' => Speciality::factory(),
            'version' => 1,
            'status' => 'published',
            'questions' => [
                ['id' => 'q1', 'type' => 'text', 'label_bn' => 'Main problem', 'label_en' => 'Main problem', 'required' => true, 'options' => []],
                ['id' => 'q2', 'type' => 'choice', 'label_bn' => 'Since when', 'label_en' => 'Since when', 'required' => false,
                    'options' => ['today', 'this_week', 'longer']],
            ],
        ];
    }

    /** The template for every speciality (speciality_id NULL). */
    public function forEverySpeciality(): static
    {
        return $this->state(fn (array $attributes) => ['speciality_id' => null]);
    }
}
