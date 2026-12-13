<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an acknowledged interaction warning on a new draft version, not tied to one item.
 *
 * @extends Factory<PrescriptionWarning>
 */
final class PrescriptionWarningFactory extends Factory
{
    protected $model = PrescriptionWarning::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'version_id' => PrescriptionVersion::factory(),
            'kind' => 'interaction',
            'item_id' => null,
            'detail' => 'Sample interaction warning.',
            'severity' => 'warning',
            'acknowledged_by_doctor' => true,
        ];
    }
}
