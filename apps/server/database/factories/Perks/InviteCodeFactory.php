<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\InviteCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a fresh login's invite code of 10 capital letters and digits.
 *
 * @extends Factory<InviteCode>
 */
final class InviteCodeFactory extends Factory
{
    protected $model = InviteCode::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'code' => fn (): string => Str::upper(Str::random(10)),
        ];
    }
}
