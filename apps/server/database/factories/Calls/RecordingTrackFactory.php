<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the audio track of a participant in a session of the recording's own consult.
 *
 * @extends Factory<RecordingTrack>
 */
final class RecordingTrackFactory extends Factory
{
    protected $model = RecordingTrack::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recording_id' => Recording::factory(),
            'call_participant_id' => fn (array $attributes) => CallParticipant::factory()->create([
                'call_session_id' => CallSession::factory()->create([
                    'consult_id' => Recording::query()->whereKey($attributes['recording_id'])->value('consult_id'),
                ])->id,
            ])->id,
            'call_session_id' => fn (array $attributes) => CallParticipant::query()->whereKey($attributes['call_participant_id'])->value('call_session_id'),
            'kind' => 'audio',
            'piece_no' => 1,
            'egress_id' => 'EG_'.Str::uuid7(),
            'status' => 'active',
        ];
    }
}
