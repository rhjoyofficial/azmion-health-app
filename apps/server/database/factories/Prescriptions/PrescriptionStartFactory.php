<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Models\User;
use App\Modules\Prescriptions\Models\PrescriptionStart;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first day is today.
 *
 * @extends Factory<PrescriptionStart>
 */
final class PrescriptionStartFactory extends Factory
{
    protected $model = PrescriptionStart::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['version_id' => PrescriptionVersion::factory()->signed(), 'starts_on' => CarbonImmutable::now()->toDateString(), 'said_by' => User::factory()];
    }
}
