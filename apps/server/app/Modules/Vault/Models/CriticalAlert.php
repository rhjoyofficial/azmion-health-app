<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Vault\CriticalAlertFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A critical value raised to the duty doctor (spec/02 critical_alerts, FR-VLT-09, RT-25, RT-35; FHIR Flag).
 * outcome_note_enc is encrypted (RT-20). duty_shift_id, assigned_doctor_id (Doctors), followup_booking_id (Booking)
 * and doctor_chat_id (WP-05) point at other modules: uuid attributes, not relations (module rule).
 * Plain model: no business rule here; the module's Actions own the rules.
 */
#[UseFactory(CriticalAlertFactory::class)]
final class CriticalAlert extends Model
{
    /** @use HasFactory<CriticalAlertFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'critical_alerts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'outcome_note_enc' => 'encrypted',
            'earlier_outcomes_enc' => 'encrypted:array',
            'raised_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'escalated_at' => 'immutable_datetime',
            'outcome_at' => 'immutable_datetime',
            'patient_sms_at' => 'immutable_datetime',
            'nobody_told_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Observation, $this> */
    public function observation(): BelongsTo
    {
        return $this->belongsTo(Observation::class, 'observation_id');
    }

    /** @return HasMany<Observation, $this> the values that joined it while it waited, the latest first (plan-WP-18 decision 28) */
    public function joined(): HasMany
    {
        return $this->hasMany(Observation::class, 'folded_into_alert_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    /** @return BelongsTo<CriticalValueRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(CriticalValueRule::class, 'rule_id');
    }
}
