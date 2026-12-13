<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\FollowUpPlan;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a video follow-up in 14 days, planned in a signed version.
 *
 * @extends Factory<FollowUpPlan>
 */
final class FollowUpPlanFactory extends Factory
{
    protected $model = FollowUpPlan::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'version_id' => PrescriptionVersion::factory()->signed(),
            'due_on' => CarbonImmutable::now()->addDays(14)->toDateString(),
            'mode' => 'video',
            'booking_id' => null,
            'status' => 'planned',
        ];
    }
}
