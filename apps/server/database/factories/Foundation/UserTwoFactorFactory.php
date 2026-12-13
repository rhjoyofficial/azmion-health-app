<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserTwoFactor>
 */
final class UserTwoFactorFactory extends Factory
{
    protected $model = UserTwoFactor::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'method' => 'pin',
            'enabled' => true,
        ];
    }

    public function totp(): static
    {
        return $this->state(fn (array $attributes) => ['method' => 'totp', 'secret_enc' => 'JBSWY3DPEHPK3PXP']);
    }
}
