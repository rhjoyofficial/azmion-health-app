<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A login (spec/02 users). No name, password or email check: nobody signs in with a password (plan-WP-07 decision
 * 3). The default has an email so the "phone or email" CHECK holds without a phone; use withPhone() for a phone.
 *
 * @extends Factory<User>
 */
final class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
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
            $phone ??= '+8801'.fake()->unique()->numerify((string) fake()->numberBetween(3, 9).'########');

            return ['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)];
        });
    }

    /** A PIN, hashed by the real PinHasher (decision 11) over the user's own id. */
    public function withPin(string $pin): static
    {
        return $this->afterMaking(function (User $user) use ($pin): void {
            // A made (not yet saved) user has no id until HasUuids fills it on insert; the hash needs it now.
            $id = $user->getKey();
            if (! is_string($id) || $id === '') {
                $user->id = $user->newUniqueId();
            }
            $user->pin_hash = app(PinHasher::class)->make($user->id, $pin);
        });
    }

    /** The second step row (user_two_factor): method pin or totp, on or off (off is recorded with when and why). */
    public function twoFactor(string $method = 'pin', bool $enabled = true): static
    {
        return $this->afterCreating(function (User $user) use ($method, $enabled): void {
            $factory = UserTwoFactor::factory();
            if ($method === 'totp') {
                $factory = $factory->totp();
            }

            $factory->create([
                'user_id' => $user->id,
                'enabled' => $enabled,
                'disabled_at' => $enabled ? null : now(),
                'disabled_reason' => $enabled ? null : 'user',
            ]);
        });
    }

    /** Sample data (FR-FND-11). */
    public function sample(): static
    {
        return $this->state(fn (array $attributes) => ['is_sample' => true]);
    }
}
