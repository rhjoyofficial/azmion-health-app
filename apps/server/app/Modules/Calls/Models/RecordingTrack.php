<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingTrackFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ONE PIECE of the sound or the picture of one person (spec/02 recording_tracks, plan-WP-16 decision 23): written as a wish before the
 * recorder is asked, finished when its file is sealed. Its participant belongs to its session (composite FK). file_id points at Core files: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $recording_id
 * @property string $call_session_id
 * @property string $call_participant_id
 * @property string $kind
 * @property int $piece_no from 1, for this person and kind
 * @property string|null $track_sid the track in the room
 * @property string|null $egress_id the job of the recorder; null until it answered
 * @property string|null $file_id
 * @property string $status
 * @property int|null $duration_ms
 * @property int|null $size_bytes
 * @property string|null $codec
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $next_piece_at when the next piece begins
 * @property int|null $offset_ms its place on the clock of the recording
 * @property string|null $sha256 the 32 raw bytes over the plain content
 * @property CarbonImmutable|null $sealed_at
 * @property CarbonImmutable|null $clear_deleted_at since when no file in clear is left
 * @property string|null $intake_key where the recorder puts the clear file
 * @property string|null $failed_reason
 * @property int $seal_refusals how often the clear file that lies there was refused
 * @property CarbonImmutable|null $seal_refused_from since when
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(RecordingTrackFactory::class)]
final class RecordingTrack extends Model
{
    /** @use HasFactory<RecordingTrackFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recording_tracks';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'piece_no' => 'integer',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'next_piece_at' => 'immutable_datetime',
            'offset_ms' => 'integer',
            'sha256' => Bytea::class,
            'sealed_at' => 'immutable_datetime',
            'seal_refusals' => 'integer',
            'seal_refused_from' => 'immutable_datetime',
            'clear_deleted_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Recording, $this> */
    public function recording(): BelongsTo
    {
        return $this->belongsTo(Recording::class, 'recording_id');
    }

    /** @return BelongsTo<CallSession, $this> */
    public function callSession(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }

    /** @return BelongsTo<CallParticipant, $this> */
    public function callParticipant(): BelongsTo
    {
        return $this->belongsTo(CallParticipant::class, 'call_participant_id');
    }
}
