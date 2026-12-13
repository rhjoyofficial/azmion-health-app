<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the user's question in a new helper chat. `refused()` is the assistant refusing a dose change.
 *
 * @extends Factory<AiChatMessage>
 */
final class AiChatMessageFactory extends Factory
{
    protected $model = AiChatMessage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'session_id' => AiChatSession::factory(),
            'role' => 'user',
            'body_enc' => 'Sample question',
            'refused' => false,
            'sent_at' => CarbonImmutable::now(),
        ];
    }

    public function refused(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'assistant',
            'capability' => 'medicine_explain',
            'refused' => true,
            'refusal_reason' => 'dose_change',
        ]);
    }
}
