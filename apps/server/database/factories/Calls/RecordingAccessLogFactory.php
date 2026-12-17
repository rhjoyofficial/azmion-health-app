<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the patient replays a recording (no reason or basis needed for that purpose).
 *
 * @extends Factory<RecordingAccessLog>
 */
final class RecordingAccessLogFactory extends Factory
{
    protected $model = RecordingAccessLog::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recording_id' => Recording::factory(),
            'user_id' => User::factory(),
            'role' => 'patient',
            'purpose' => 'patient_replay',
            'started_at' => CarbonImmutable::now(),
        ];
    }
}
