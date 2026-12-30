<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallParticipantFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone in a call session (spec/02 call_participants, FR-CALL-01, 08). user_id is NULL only for the AI agent.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $call_session_id
 * @property string|null $user_id
 * @property string $role
 * @property string $livekit_identity
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $left_at
 * @property int $drop_count
 * @property int $audio_fallback_seconds
 * @property bool $connected
 * @property CarbonImmutable|null $token_at
 * @property CarbonImmutable|null $tried_at
 * @property string|null $tried_reason
 * @property CarbonImmutable|null $seen_at
 * @property CarbonImmutable|null $removed_at
 * @property string|null $removed_reason
 * @property int $video_seconds
 * @property string|null $device_session_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CallParticipantFactory::class)]
final class CallParticipant extends Model
{
    /** `removed_reason` of a doctor whose patient of "a doctor now" went back into the line. */
    public const string OTHER_DOCTOR = 'other_doctor';

    /** @use HasFactory<CallParticipantFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_participants';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'joined_at' => 'immutable_datetime',
            'left_at' => 'immutable_datetime',
            'drop_count' => 'integer',
            'audio_fallback_seconds' => 'integer',
            'connected' => 'boolean',
            'token_at' => 'immutable_datetime',
            'tried_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'video_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CallSession, $this> */
    public function callSession(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
