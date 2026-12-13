<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a fresh login signed up with a fresh invite code, not yet qualified (no paid purchase, no reward).
 *
 * @extends Factory<InviteRedemption>
 */
final class InviteRedemptionFactory extends Factory
{
    protected $model = InviteRedemption::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'invite_code_id' => InviteCode::factory(),
            'invitee_user_id' => User::factory(),
        ];
    }
}
