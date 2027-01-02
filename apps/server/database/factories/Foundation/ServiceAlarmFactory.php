<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\ServiceAlarm;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceAlarm>
 */
final class ServiceAlarmFactory extends Factory
{
    protected $model = ServiceAlarm::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'service' => 'calls',
            'detail' => 'Connection refused',
            'started_at' => CarbonImmutable::now(),
        ];
    }
}
