<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataRightsRequest>
 */
final class DataRightsRequestFactory extends Factory
{
    protected $model = DataRightsRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'requested_by' => User::factory(),
            'type' => 'export',
            'status' => 'received',
            'due_at' => CarbonImmutable::now()->addDays(30),
        ];
    }

    /** plan-WP-08 decision 24: born from a withdrawal of tick 1. */
    public function fromConsentWithdrawal(): static
    {
        return $this->state(fn (array $attributes) => ['origin' => 'consent_withdrawal']);
    }

    /** plan-WP-08 decision 29: opened by operations for the person (AD-23). */
    public function fromOperations(): static
    {
        return $this->state(fn (array $attributes) => ['origin' => 'operations']);
    }
}
