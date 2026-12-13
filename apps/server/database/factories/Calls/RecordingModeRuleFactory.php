<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Calls\Models\RecordingModeRule;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active audio-only rule for one whole speciality, set by a staff login.
 *
 * @extends Factory<RecordingModeRule>
 */
final class RecordingModeRuleFactory extends Factory
{
    protected $model = RecordingModeRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'speciality_id' => Speciality::factory(),
            'booking_kind' => null,
            'mode' => 'audio_only',
            'reason' => 'Patient privacy in this speciality',
            'set_by' => User::factory()->kind('staff'),
            'is_active' => true,
        ];
    }
}
