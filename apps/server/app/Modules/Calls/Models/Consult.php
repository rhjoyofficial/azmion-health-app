<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\ConsultFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A consult (spec/02 consults, FHIR Encounter, FR-CALL-01 to 11, RT-31), created WITH its booking. The database
 * ties it to its booking's patient and doctor (composite FKs) and lets the doctor change only while the consult is
 * pending_payment or waiting; doctor_id is NULL while an instant booking waits (plan-WP-04 decision 5).
 * booking_id, person_id, doctor_id, duty_shift_id and consent_record_id point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $booking_id
 * @property string $person_id
 * @property string|null $doctor_id
 * @property string $mode
 * @property string $label
 * @property string|null $assisted_by_user_id
 * @property string|null $duty_shift_id
 * @property CarbonImmutable|null $doctor_changed_at
 * @property string|null $consent_record_id
 * @property string $status
 * @property int $video_seconds
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $close_kind
 * @property string|null $close_reason_enc
 * @property string|null $closed_by
 * @property bool $closed_for_doctor
 * @property CarbonImmutable|null $checklist_done_at
 * @property string|null $service_outcome
 * @property string|null $service_outcome_note
 * @property CarbonImmutable|null $followup_window_until
 * @property array<string, mixed>|null $quality_summary
 * @property string $recording_mode
 * @property string $recording_mode_source
 * @property bool $ai_listening_allowed
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ConsultFactory::class)]
final class Consult extends Model
{
    /** @use HasFactory<ConsultFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'consults';

    protected $guarded = [];

    protected $hidden = ['close_reason_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'video_seconds' => 'integer',
            'ai_listening_allowed' => 'boolean',
            'quality_summary' => 'array',
            'doctor_changed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'close_reason_enc' => 'encrypted',
            'closed_for_doctor' => 'boolean',
            'checklist_done_at' => 'immutable_datetime',
            'followup_window_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The call is over and nobody has said yet whether it gave care: the money waits, and the office has to answer. Closing the consult
     * answers nothing, so the status is not asked (plan-WP-17 decision 24). The one question for the list, its count and its alarm.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWaitsForAnswer(Builder $query): void
    {
        $query->whereNotNull('ended_at')->whereNull('service_outcome');
    }

    /** @return BelongsTo<User, $this> */
    public function assistedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assisted_by_user_id');
    }

    /** @return HasMany<ConsultChecklistItem, $this> */
    public function checklistItems(): HasMany
    {
        return $this->hasMany(ConsultChecklistItem::class, 'consult_id');
    }

    /** @return HasMany<CallSession, $this> */
    public function callSessions(): HasMany
    {
        return $this->hasMany(CallSession::class, 'consult_id');
    }

    /** @return HasMany<CallInvite, $this> */
    public function invites(): HasMany
    {
        return $this->hasMany(CallInvite::class, 'consult_id');
    }

    /** @return HasMany<CallMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(CallMessage::class, 'consult_id');
    }

    /** @return HasOne<Recording, $this> */
    public function recording(): HasOne
    {
        return $this->hasOne(Recording::class, 'consult_id');
    }
}
