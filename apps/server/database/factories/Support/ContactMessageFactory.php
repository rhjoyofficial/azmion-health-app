<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Core\Crypto\BlindIndex;
use App\Modules\Support\Models\ContactMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open question of somebody without a login, with a phone number, due in 24 hours.
 *
 * @extends Factory<ContactMessage>
 */
final class ContactMessageFactory extends Factory
{
    protected $model = ContactMessage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'MSG-2026-'.fake()->unique()->numerify('######'),
            'topic' => 'question',
            'name_enc' => 'Karim Uddin',
            'phone_enc' => '+8801711000091',
            'phone_hash' => fn (array $attributes) => $attributes['phone_enc'] === null ? null : BlindIndex::of(BlindIndex::PHONE, (string) $attributes['phone_enc']),
            'email_enc' => null,
            'body_enc' => 'Do you have a heart doctor on Fridays?',
            'video_id' => null,
            'locale' => 'bn',
            'status' => 'open',
            'due_at' => CarbonImmutable::now()->addDay(),
        ];
    }

    public function complaint(): static
    {
        return $this->state(['topic' => 'complaint', 'body_enc' => 'Nobody called me back.']);
    }
}
