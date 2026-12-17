<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Support\Models\Complaint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open technical complaint raised by a patient about themself, due in 72 hours, not tied to a booking or
 * consult (consult_id is left NULL: its FK comes in 001100).
 *
 * @extends Factory<Complaint>
 */
final class ComplaintFactory extends Factory
{
    protected $model = Complaint::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'CMP-2026-'.fake()->unique()->numerify('######'),
            'person_id' => Person::factory(),
            'raised_by' => fn (array $attributes) => $attributes['person_id'] === null
                ? User::factory()
                : (Person::query()->whereKey($attributes['person_id'])->value('user_id') ?? User::factory()),
            'category' => 'technical',
            'consult_id' => null,
            'booking_id' => null,
            'description_enc' => 'The video froze twice during the call.',
            'status' => 'open',
            'assigned_to' => null,
            'due_at' => CarbonImmutable::now()->addHours(72),
            'resolution_enc' => null,
            'closed_at' => null,
        ];
    }

    /** Closed with a resolution. */
    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'closed',
            'resolution_enc' => 'Explained the network check; the patient was satisfied.',
            'closed_at' => CarbonImmutable::now(),
        ]);
    }
}
