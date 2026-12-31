<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\FraudSignal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FraudSignal>
 */
final class FraudSignalFactory extends Factory
{
    protected $model = FraudSignal::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'signal' => 'many_accounts_one_device',
            'subject_type' => 'users',
            'subject_id' => (string) Str::uuid7(),
            'score' => 60,
            'details' => ['accounts' => 4],
            'status' => 'open',
            'amount' => 4,
            'last_at' => static fn (array $attributes): mixed => $attributes['created_at'] ?? CarbonImmutable::now(),
        ];
    }
}
