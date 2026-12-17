<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open "wrong information" report by a patient login on a new video, not yet handled.
 *
 * @extends Factory<HealthVideoReport>
 */
final class HealthVideoReportFactory extends Factory
{
    protected $model = HealthVideoReport::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'video_id' => HealthVideo::factory(),
            'reporter_user_id' => User::factory()->kind('patient'),
            'reason' => 'wrong_information',
            'note' => null,
            'status' => 'open',
            'handled_by' => null,
            'handled_at' => null,
            'action_note' => null,
        ];
    }
}
