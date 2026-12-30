<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionChangeWatch;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a change that was told now and that nobody has opened.
 *
 * @extends Factory<PrescriptionChangeWatch>
 */
final class PrescriptionChangeWatchFactory extends Factory
{
    protected $model = PrescriptionChangeWatch::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['version_id' => PrescriptionVersion::factory()->signed(), 'what' => PrescriptionChangeWatch::CHANGED, 'told_at' => CarbonImmutable::now()];
    }
}
