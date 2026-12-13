<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Foundation\Models\AuthEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A wrong PIN of a user, from a /24 network prefix.
 *
 * @extends Factory<AuthEvent>
 */
final class AuthEventFactory extends Factory
{
    protected $model = AuthEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'event' => 'pin_failed',
            'factor' => 'pin',
            'ip' => '203.0.113.0/24',
            'occurred_at' => CarbonImmutable::now(),
        ];
    }
}
