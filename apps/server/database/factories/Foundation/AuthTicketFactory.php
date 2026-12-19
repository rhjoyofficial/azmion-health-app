<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Models\AuthTicket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A live second-step ticket of a patient on the patient website (the ticket itself is not kept: only its hash).
 *
 * @extends Factory<AuthTicket>
 */
final class AuthTicketFactory extends Factory
{
    protected $model = AuthTicket::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'ticket_hash' => hash('sha256', random_bytes(32), true),
            'kind' => 'second_step',
            'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801'.fake()->numerify('#########')),
            'user_id' => User::factory(),
            'account_kind' => 'patient',
            'surface' => 'patient_web',
            'attempts' => 0,
            'expires_at' => CarbonImmutable::now()->addMinutes(5),
        ];
    }

    /** A sign-up ticket: no account exists yet. */
    public function signUp(): static
    {
        return $this->state(fn (array $attributes) => ['kind' => 'sign_up', 'user_id' => null]);
    }
}
