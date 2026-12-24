<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a live hold on a person, placed by a staff login, with a reason of at least 20 characters (CHECK).
 *
 * @extends Factory<LegalHold>
 */
final class LegalHoldFactory extends Factory
{
    protected $model = LegalHold::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'consult_id' => null,
            'reason' => 'Court order 2026 number '.fake()->numerify('#####'),
            'placed_by' => User::factory()->kind('staff'),
        ];
    }

    /** A hold on one consult instead of a person (exactly one subject, legal_holds_subject_check). */
    public function onConsult(string $consultId): static
    {
        return $this->state(fn (array $attributes) => ['person_id' => null, 'consult_id' => $consultId]);
    }
}
