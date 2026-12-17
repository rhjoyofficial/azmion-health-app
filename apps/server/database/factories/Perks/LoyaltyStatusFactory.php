<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\LoyaltyStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a fresh login with no usage in the window and no tier, computed now.
 *
 * @extends Factory<LoyaltyStatus>
 */
final class LoyaltyStatusFactory extends Factory
{
    protected $model = LoyaltyStatus::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'spend_taka_window' => 0,
            'paid_consults_window' => 0,
            'tier_id' => null,
            'computed_at' => CarbonImmutable::now(),
        ];
    }
}
