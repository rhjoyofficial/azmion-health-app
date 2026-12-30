<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiJob;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a ready OCR extract for a person, with no consult (FR-VLT-06). `forConsult()` makes a SOAP draft of a
 * new consult, about that consult's patient, from a job of the same consult.
 *
 * @extends Factory<AiDraft>
 */
final class AiDraftFactory extends Factory
{
    protected $model = AiDraft::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            // First, so the closures of forConsult() see the created consult.
            'consult_id' => null,
            'person_id' => Person::factory(),
            'kind' => 'ocr_extract',
            'ai_job_id' => AiJob::factory()->state(['kind' => 'ocr', 'capability' => 'vault.ocr']),
            'status' => 'ready',
            'content_enc' => '{"lines":[]}',
        ];
    }

    public function forConsult(): static
    {
        return $this->state([
            'consult_id' => Consult::factory(),
            'person_id' => fn (array $attributes) => Consult::query()->whereKey($attributes['consult_id'])->value('person_id'),
            'for_doctor_id' => Doctor::factory(),
            'kind' => 'soap',
            'ai_job_id' => fn (array $attributes) => AiJob::factory()->create(['kind' => 'soap_draft', 'consult_id' => $attributes['consult_id']])->id,
        ]);
    }
}
