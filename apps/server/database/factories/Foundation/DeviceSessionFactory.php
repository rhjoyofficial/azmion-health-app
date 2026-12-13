<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceSession>
 */
final class DeviceSessionFactory extends Factory
{
    protected $model = DeviceSession::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'app' => 'patient_app',
            'platform' => 'android',
            'device_name' => 'Samsung A15',
            'last_seen_at' => CarbonImmutable::now(),
        ];
    }
}
