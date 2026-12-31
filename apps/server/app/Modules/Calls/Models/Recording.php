<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The recording of a consult (spec/02 recordings, FR-CALL-09, BR-07): one per consult, kept until retention_until. A call that ran
 * without the recorder has a row too, `not_recorded` with its reason (plan-WP-16 decision 26).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $mode
 * @property string $status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $patient_replay_until
 * @property CarbonImmutable $retention_until
 * @property CarbonImmutable|null $video_retention_until
 * @property int $gap_ms how much of the talk is missing
 * @property int|null $keep_from_ms only when nothing but the spoken consent is kept: where it begins
 * @property string|null $not_recorded_reason
 * @property CarbonImmutable|null $transcript_opened_at since when a machine has listened to it
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(RecordingFactory::class)]
final class Recording extends Model
{
    /** @use HasFactory<RecordingFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recordings';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'patient_replay_until' => 'immutable_datetime',
            'retention_until' => 'immutable_datetime',
            'video_retention_until' => 'immutable_datetime',
            'gap_ms' => 'integer',
            'keep_from_ms' => 'integer',
            'transcript_opened_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Consult, $this> */
    public function consult(): BelongsTo
    {
        return $this->belongsTo(Consult::class, 'consult_id');
    }

    /** @return HasMany<RecordingTrack, $this> */
    public function tracks(): HasMany
    {
        return $this->hasMany(RecordingTrack::class, 'recording_id');
    }

    /** @return HasMany<RecordingReplay, $this> */
    public function replays(): HasMany
    {
        return $this->hasMany(RecordingReplay::class, 'recording_id');
    }
}
