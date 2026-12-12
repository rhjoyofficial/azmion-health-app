<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorApprovalReview>
 */
final class DoctorApprovalReviewFactory extends Factory
{
    protected $model = DoctorApprovalReview::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'reviewer_id' => User::factory()->kind('staff'),
            'checklist' => ['bmdc_checked' => ['checked' => true, 'note' => null]],
            'decision' => 'approve',
            'reason' => null,
            'decided_at' => CarbonImmutable::now(),
        ];
    }
}
