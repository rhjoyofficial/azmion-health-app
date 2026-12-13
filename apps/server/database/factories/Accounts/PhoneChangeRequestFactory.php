<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhoneChangeRequest>
 */
final class PhoneChangeRequestFactory extends Factory
{
    protected $model = PhoneChangeRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'old_phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801'.fake()->unique()->numerify('#########')),
            'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801'.fake()->unique()->numerify('#########')),
            'method' => 'old_and_new_codes',
            'status' => 'pending',
        ];
    }
}
