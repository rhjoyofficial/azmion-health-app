<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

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

    /** Its contents are the ones its generic name says; it stands in its list, and the contents are closed. */
    public function configure(): static
    {
        return $this->afterCreating(function (Medicine $medicine): void {
            DB::table('medicine_batch_members')->insert(['batch_id' => $medicine->import_batch_id, 'medicine_id' => $medicine->id]);
            foreach (IngredientFactory::named($medicine->generic_name) as $ingredientId) {
                DB::table('medicine_ingredients')->insert(['medicine_id' => $medicine->id, 'ingredient_id' => $ingredientId, 'strength' => $medicine->strength]);
            }
            $medicine->update(['contents_closed_at' => $medicine->created_at]);
        });
    }
}
