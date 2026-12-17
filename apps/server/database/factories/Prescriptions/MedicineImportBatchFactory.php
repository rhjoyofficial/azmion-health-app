<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Models\User;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a loaded (not yet active) sample import; only one batch may be active, so tests set 'active' themselves.
 *
 * @extends Factory<MedicineImportBatch>
 */
final class MedicineImportBatchFactory extends Factory
{
    protected $model = MedicineImportBatch::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'source' => 'sample',
            'file_id' => null,
            'row_count' => 0,
            'imported_by' => User::factory()->kind('staff'),
            'status' => 'loaded',
        ];
    }
}
