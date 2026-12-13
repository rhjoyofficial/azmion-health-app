<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Models\AiChatSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a helper chat started ten minutes ago by a patient login about a person (any person: a family member
 * is allowed; the Action checks access), still normal.
 *
 * @extends Factory<AiChatSession>
 */
final class AiChatSessionFactory extends Factory
{
    protected $model = AiChatSession::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'person_id' => Person::factory(),
            'started_at' => CarbonImmutable::now()->subMinutes(10),
            'last_message_at' => CarbonImmutable::now(),
            'highest_triage' => 'normal',
        ];
    }
}
