<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a patient who joined a new call session.
 *
 * @extends Factory<CallParticipant>
 */
final class CallParticipantFactory extends Factory
{
    protected $model = CallParticipant::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'call_session_id' => CallSession::factory(),
            'user_id' => User::factory(),
            'role' => 'patient',
            'livekit_identity' => 'user-'.Str::uuid7(),
            'joined_at' => CarbonImmutable::now(),
            'drop_count' => 0,
            'audio_fallback_seconds' => 0,
        ];
    }
}
