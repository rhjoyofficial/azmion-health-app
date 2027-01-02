<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a queued SOAP draft job on a new vendor, not tied to a consult. `succeeded()` finishes it.
 *
 * @extends Factory<AiJob>
 */
final class AiJobFactory extends Factory
{
    protected $model = AiJob::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            // First, so the closure of the subject sees the created consult.
            'consult_id' => null,
            'kind' => 'soap_draft',
            'capability' => 'doctor.drafts',
            // Any uuid: the subject has no foreign key.
            'subject_type' => 'consult',
            'subject_id' => fn (array $attributes) => $attributes['consult_id'] ?? (string) Str::uuid7(),
            'vendor_id' => AiVendor::factory(),
            'status' => 'queued',
        ];
    }

    public function succeeded(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'succeeded',
            'started_at' => CarbonImmutable::now()->subSeconds(5),
            'finished_at' => CarbonImmutable::now(),
            'input_tokens' => 1200,
            'output_tokens' => 300,
        ]);
    }
}
