<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a patient replay copy queued for composing, expiring in seven days.
 *
 * @extends Factory<RecordingReplay>
 */
final class RecordingReplayFactory extends Factory
{
    protected $model = RecordingReplay::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recording_id' => Recording::factory(),
            'purpose' => 'patient_replay',
            'status' => 'queued',
            'expires_at' => CarbonImmutable::now()->addDays(7),
        ];
    }
}
