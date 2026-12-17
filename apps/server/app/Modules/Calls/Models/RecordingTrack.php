<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingTrackFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One LiveKit egress track of a recording (spec/02 recording_tracks). Its participant belongs to its session
 * (composite FK). file_id points at Core files: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $recording_id
 * @property string $call_session_id
 * @property string $call_participant_id
 * @property string $kind
 * @property string $egress_id
 * @property string|null $file_id
 * @property string $status
 * @property int|null $duration_ms
 * @property int|null $size_bytes
 * @property string|null $codec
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
