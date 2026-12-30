<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionPrivateWarning;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the words behind a warning of a draft.
 *
 * @extends Factory<PrescriptionPrivateWarning>
 */
final class PrescriptionPrivateWarningFactory extends Factory
{
    protected $model = PrescriptionPrivateWarning::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'warning_id' => PrescriptionWarning::factory(),
            'version_id' => fn (array $attributes) => PrescriptionWarning::query()->whereKey($attributes['warning_id'])->value('version_id'),
            'conflict_id' => PrescriptionPrivateConflict::factory(),
            'detail_enc' => 'Sample sentence.',
            'reason_enc' => null,
        ];
    }
}
