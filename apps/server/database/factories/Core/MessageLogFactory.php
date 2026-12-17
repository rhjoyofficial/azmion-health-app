<?php

declare(strict_types=1);

namespace Database\Factories\Core;

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Models\MessageLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a one-time code SMS written to the log only (sample mode), to a random Bangladeshi number kept as its
 * blind index and masked form.
 *
 * @extends Factory<MessageLog>
 */
final class MessageLogFactory extends Factory
{
    protected $model = MessageLog::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $phone = '+8801'.fake()->unique()->numerify('#########');

        return [
            'channel' => 'sms',
            'to_hash' => BlindIndex::of(BlindIndex::PHONE, $phone),
            'to_masked' => '01XXXXXX'.substr($phone, -3),
            'template_key' => 'otp.code',
            'body_enc' => 'Your BioHealth code is '.fake()->numerify('######'),
            'provider' => 'log_only',
            'status' => 'logged',
            'provider_ref' => null,
        ];
    }

    /** An SMS to this number (E.164), so a test can look it up by its blind index. */
    public function to(string $phone): static
    {
        return $this->state(fn (array $attributes) => [
            'to_hash' => BlindIndex::of(BlindIndex::PHONE, $phone),
            'to_masked' => '01XXXXXX'.substr($phone, -3),
        ]);
    }
}
