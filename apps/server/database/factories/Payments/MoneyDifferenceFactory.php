<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open difference of the amount of a fresh payment.
 *
 * @extends Factory<MoneyDifference>
 */
final class MoneyDifferenceFactory extends Factory
{
    protected $model = MoneyDifference::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'amount',
            'payment_id' => Payment::factory(),
            'expected_paisa' => 50000,
            'found_paisa' => 1000,
            'found_at' => fn () => CarbonImmutable::now(),
            'last_seen_at' => fn (array $attributes) => $attributes['found_at'],
            'status' => 'open',
        ];
    }
}
