<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\TranscriptSegmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One transcribed line of a call (spec/02 transcript_segments, FR-AID-02, 06). Not partitioned (RT-52, plan-WP-05
 * R21), so (call_participant_id, origin, seq) is the retry guard on its own. The participant belongs to the session and
 * the session to the consult (composite FKs). Text is encrypted. The ids point at the Calls module: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $call_session_id
 * @property string $call_participant_id
 * @property string $speaker_side
 * @property string $origin live or after_call
 * @property string|null $recording_track_id
 * @property int $seq
 * @property int $start_ms
 * @property int $end_ms
 * @property string $text_enc
 * @property int|null $confidence_bp
 * @property string|null $language
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(TranscriptSegmentFactory::class)]
final class TranscriptSegment extends Model
{
    /** @use HasFactory<TranscriptSegmentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'transcript_segments';

    protected $guarded = [];

    protected $hidden = ['text_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'start_ms' => 'integer',
            'end_ms' => 'integer',
            'text_enc' => 'encrypted',
            'confidence_bp' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
