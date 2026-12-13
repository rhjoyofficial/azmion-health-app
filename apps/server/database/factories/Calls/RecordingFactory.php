<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an audio + video recording of a consult in progress, kept five years (BR-07).
 *
 * @extends Factory<Recording>
 */
final class RecordingFactory extends Factory
{
    protected $model = Recording::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'mode' => 'audio_video',
            'status' => 'recording',
            'started_at' => CarbonImmutable::now(),
            'retention_until' => CarbonImmutable::now()->addYears(5),
        ];
    }
}
