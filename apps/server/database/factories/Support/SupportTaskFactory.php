<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Modules\Accounts\Models\Person;
use App\Modules\Support\Models\SupportTask;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open care call for a fresh person, due in two hours, not tied to a booking or consult (consult_id is
 * left NULL: its FK comes in 001100).
 *
 * @extends Factory<SupportTask>
 */
final class SupportTaskFactory extends Factory
{
    protected $model = SupportTask::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'care_call',
            'booking_id' => null,
            'consult_id' => null,
            'person_id' => Person::factory(),
            'status' => 'open',
            'assigned_to' => null,
            'due_at' => CarbonImmutable::now()->addHours(2),
            'outcome_note_enc' => null,
        ];
    }

    /** Done, with the word about what happened that every end needs. */
    public function done(string $note = 'Spoke to the patient'): static
    {
        return $this->state(['status' => 'done', 'done_at' => CarbonImmutable::now(), 'outcome_note_enc' => $note]);
    }
}
