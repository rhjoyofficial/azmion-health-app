<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiLivePrompt;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an "ask about" hint shown now in a consult in progress, made by a live-transcript job of that consult.
 *
 * @extends Factory<AiLivePrompt>
 */
final class AiLivePromptFactory extends Factory
{
    protected $model = AiLivePrompt::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'ai_job_id' => fn (array $attributes) => AiJob::factory()->create(['kind' => 'live_transcript', 'capability' => 'doctor.live_transcript', 'consult_id' => $attributes['consult_id']])->id,
            'kind' => 'ask_about',
            'text_enc' => 'Sample hint',
            'source_segment_ids' => [],
            'shown_at' => CarbonImmutable::now(),
        ];
    }
}
