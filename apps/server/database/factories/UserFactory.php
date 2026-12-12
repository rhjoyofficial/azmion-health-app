<?php

namespace Database\Factories;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'account_kind' => 'patient',
        ];
    }

    /** A login of another kind: doctor, partner or staff. */
    public function kind(string $kind): static
    {
        return $this->state(fn (array $attributes) => ['account_kind' => $kind]);
    }

    /** A phone number, encrypted with its blind index (pass E.164, or get a random +8801 number). */
    public function withPhone(?string $phone = null): static
    {
        return $this->state(function (array $attributes) use ($phone): array {
            $phone ??= '+8801'.fake()->unique()->numerify('#########');

            return ['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)];
        });
    }

    /** Sample data (FR-FND-11). */
    public function sample(): static
    {
        return $this->state(fn (array $attributes) => ['is_sample' => true]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
