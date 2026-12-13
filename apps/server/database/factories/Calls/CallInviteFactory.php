<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a live invite with a 32-byte code hash, valid for 15 minutes.
 *
 * @extends Factory<CallInvite>
 */
final class CallInviteFactory extends Factory
{
    protected $model = CallInvite::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'invited_user_id' => User::factory(),
            'invited_by' => User::factory(),
            'code_hash' => random_bytes(32),
            'expires_at' => CarbonImmutable::now()->addMinutes(15),
        ];
    }
}
