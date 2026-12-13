<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a text message in a consult in progress.
 *
 * @extends Factory<CallMessage>
 */
final class CallMessageFactory extends Factory
{
    protected $model = CallMessage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'sender_user_id' => User::factory(),
            'body_enc' => 'I have had fever since yesterday.',
            'sent_at' => CarbonImmutable::now(),
        ];
    }
}
