<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the next line of a patient participant of a new call, with that participant's session and consult.
 *
 * @extends Factory<TranscriptSegment>
 */
final class TranscriptSegmentFactory extends Factory
{
    protected $model = TranscriptSegment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'call_participant_id' => CallParticipant::factory(),
            'call_session_id' => fn (array $attributes) => CallParticipant::query()->whereKey($attributes['call_participant_id'])->value('call_session_id'),
            'consult_id' => fn (array $attributes) => CallSession::query()->whereKey($attributes['call_session_id'])->value('consult_id'),
            'speaker_side' => 'patient',
            'seq' => fn (array $attributes): int => (int) TranscriptSegment::query()
                ->where('call_participant_id', $attributes['call_participant_id'])->max('seq') + 1,
            'start_ms' => 0,
            'end_ms' => 1500,
            'text_enc' => 'Sample transcript line',
            'confidence_bp' => 9000,
            'language' => 'bn',
        ];
    }
}
