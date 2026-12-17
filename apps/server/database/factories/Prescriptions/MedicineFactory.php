<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a sample paracetamol tablet of a new import batch.
 *
 * @extends Factory<Medicine>
 */
final class MedicineFactory extends Factory
{
    protected $model = Medicine::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'brand_name' => 'Sample '.fake()->unique()->lexify('??????'),
            'generic_name' => 'paracetamol',
            'strength' => '500 mg',
            'form' => 'tablet',
            'manufacturer' => 'Sample Pharma',
            'import_batch_id' => MedicineImportBatch::factory(),
            'is_active' => true,
            'is_sample' => true,
        ];
    }
}
