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

    /**
     * plan-WP-08 decision 37: a guest's support number move, pending, with both matches recorded (the CHECK needs
     * them) and the new number, its hash and its encrypted copy from one number.
     */
    public function support(bool $nameMatched = true, bool $birthDateMatched = true): static
    {
        return $this->state(function (array $attributes) use ($nameMatched, $birthDateMatched): array {
            $phone = '+8801'.fake()->unique()->numerify('#########');

            return [
                'method' => 'support_check',
                'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone),
                'new_phone_enc' => $phone,
                'name_matched' => $nameMatched,
                'birth_date_matched' => $birthDateMatched,
                'wait_hours' => 24,
            ];
        });
    }
}
