<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An optional extra type, as an admin would add it. The types of the migration are there already.
 *
 * @extends Factory<DoctorDocumentType>
 */
final class DoctorDocumentTypeFactory extends Factory
{
    protected $model = DoctorDocumentType::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'sample-type-'.fake()->unique()->numerify('######'),
            'name_bn' => 'Sample type',
            'name_en' => 'Sample type',
            'is_required' => false,
            'required_when' => DoctorDocumentType::ALWAYS,
            'accepts' => ['image/jpeg', 'image/png', 'application/pdf'],
            'sort' => 50,
        ];
    }

    /** Every doctor must have it. */
    public function required(): static
    {
        return $this->state(fn (array $attributes) => ['is_required' => true]);
    }
}
