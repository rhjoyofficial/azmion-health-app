<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One LiveKit room of a consult (spec/02 call_sessions): a reconnect keeps the session, a call-back after a drop
 * opens the next attempt. `created_at` is the opening of the room, `started_at` the moment the doctor pressed "Start",
 * `gate_opened_at` the moment the two could hear each other (plan-WP-16 decision 8).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property int $attempt_no
 * @property string $livekit_room
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_reason
 * @property string $node
 * @property string|null $opened_by_role
 * @property CarbonImmutable|null $gate_opened_at
 * @property string|null $gate_reason
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $closed_at
 * @property int $together_seconds
 * @property CarbonImmutable|null $decide_until
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision
 * @property string|null $decided_by
 * @property bool $decided_by_system
 * @property string|null $doctor_statement
 * @property string|null $doctor_statement_note
 * @property CarbonImmutable|null $doctor_statement_at
 * @property CarbonImmutable|null $recorder_asked_at since when we want a recording
 * @property CarbonImmutable|null $recorder_waived_at the doctor begins without one
 * @property CarbonImmutable|null $consent_until the clock of a consent by voice
 * @property CarbonImmutable|null $consent_agreed_at
 * @property CarbonImmutable|null $consent_confirmed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CallSessionFactory::class)]
final class CallSession extends Model
{
    /** @use HasFactory<CallSessionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_sessions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'gate_opened_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'together_seconds' => 'integer',
            'decide_until' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decided_by_system' => 'boolean',
            'doctor_statement_at' => 'immutable_datetime',
            'recorder_asked_at' => 'immutable_datetime',
            'recorder_waived_at' => 'immutable_datetime',
            'consent_until' => 'immutable_datetime',
            'consent_agreed_at' => 'immutable_datetime',
            'consent_confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Consult, $this> */
    public function consult(): BelongsTo
    {
        return $this->belongsTo(Consult::class, 'consult_id');
    }

    /** @return HasMany<CallParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(CallParticipant::class, 'call_session_id');
    }

    /** @return HasMany<CallRing, $this> */
    public function rings(): HasMany
    {
        return $this->hasMany(CallRing::class, 'call_session_id');
    }

    /** @return HasMany<CallDrop, $this> */
    public function drops(): HasMany
    {
        return $this->hasMany(CallDrop::class, 'call_session_id');
    }
}
