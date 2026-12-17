<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionTest;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a complete blood count in a new draft version.
 *
 * @extends Factory<PrescriptionTest>
 */
final class PrescriptionTestFactory extends Factory
{
    protected $model = PrescriptionTest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'version_id' => PrescriptionVersion::factory(),
            'test_code' => 'CBC',
            'test_name' => 'Complete blood count',
            'sort' => 1,
        ];
    }
}
