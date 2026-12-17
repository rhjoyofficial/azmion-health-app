<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the standard 720p stream (2500 kbps) of a new draft video, still processing, with its playlist file row.
 * `->ready()` marks it ready; `->lowData()` makes the 360p low-data stream (800 kbps). The heights and bitrates are the
 * Education encoding ladder (plan-WP-05 decision 18, open question 2).
 *
 * @extends Factory<HealthVideoRendition>
 */
final class HealthVideoRenditionFactory extends Factory
{
    protected $model = HealthVideoRendition::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'video_id' => HealthVideo::factory(),
            'kind' => 'standard',
            'file_id' => fn (): string => HealthVideoFactory::sampleFileId('application/vnd.apple.mpegurl'),
            'height' => 720,
            'bitrate_kbps' => 2500,
            'status' => 'processing',
            'error' => null,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'ready', 'error' => null]);
    }

    public function lowData(): static
    {
        return $this->state(fn (array $attributes) => ['kind' => 'low_data', 'height' => 360, 'bitrate_kbps' => 800]);
    }
}
