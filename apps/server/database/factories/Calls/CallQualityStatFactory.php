<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: one good minute with video for a new participant, at the current whole UTC minute (a month the
 * migration made a partition for). The participant and consult are real rows, though the table has no FK.
 *
 * @extends Factory<CallQualityStat>
 */
final class CallQualityStatFactory extends Factory
{
    protected $model = CallQualityStat::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'minute' => CarbonImmutable::now('UTC')->startOfMinute(),
            'call_participant_id' => CallParticipant::factory(),
            'consult_id' => fn (array $attributes) => CallSession::query()
                ->whereKey(CallParticipant::query()->whereKey($attributes['call_participant_id'])->value('call_session_id'))
                ->value('consult_id'),
            'bitrate_kbps' => 900,
            'packet_loss_pm' => 5,
            'rtt_ms' => 80,
            'quality' => 'good',
            'video_on' => true,
        ];
    }
}
