<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\ServiceCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceCheck>
 */
final class ServiceCheckFactory extends Factory
{
    protected $model = ServiceCheck::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'service' => 'postgres',
            'checked_at' => CarbonImmutable::now(),
            'ok' => true,
            'latency_ms' => 3,
        ];
    }
}
