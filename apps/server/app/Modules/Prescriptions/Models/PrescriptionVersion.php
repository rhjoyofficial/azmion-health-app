<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One version of a prescription (spec/02 prescription_versions, FHIR Composition + Provenance, BR-13). Created as a
 * draft; once signed the database freezes it (only signed -> superseded or cancelled, and the PDF set once) and
 * refuses any write to its items, tests and warnings. rule_set_id, signed_by_doctor_id, pdf_file_id,
 * signed_device_session_id and ai_draft_id point at other modules or WP-05: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $prescription_id
 * @property int $version_no
 * @property string $status
 * @property string|null $diagnosis_enc
 * @property string|null $diagnosis_code
 * @property string|null $chief_complaint_enc
 * @property string|null $findings_enc
 * @property string|null $advice_bn
 * @property string|null $advice_en
 * @property int|null $follow_up_after_days
 * @property string $rule_set_id
 * @property string|null $mode_at_sign
 * @property int|null $video_seconds_at_sign
 * @property CarbonImmutable|null $signed_at
 * @property string|null $signed_by_doctor_id
 * @property string|null $signed_device_session_id
 * @property string|null $signature_method
 * @property string|null $content_hash
 * @property string|null $pdf_file_id
 * @property string $paper_size
 * @property string|null $amend_reason
 * @property string|null $cancel_reason
 * @property string|null $ai_draft_id
 * @property string|null $safety_facts_enc
 * @property string|null $patient_words_enc
 * @property string|null $record_words_enc
 * @property string|null $record_hash
 * @property string|null $check_number_enc
 * @property string|null $seal
 * @property string|null $seal_key_id
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $emptied_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionVersionFactory::class)]
final class PrescriptionVersion extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<PrescriptionVersionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_versions';

    /** One that ended with its health record and stays only for an order is on no page and in no list any more. */
    protected static function booted(): void
    {
        self::addGlobalScope('not_emptied', static fn (Builder $papers) => $papers->whereNull('prescription_versions.emptied_at'));
    }

    /**
     * What stands in the log as it is: the name and the hash of a list of seals (SealLists), which the nightly check compares, that a
     * reason was given, and that a medical lead cancelled for the own side.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return array_fill_keys(['list_file', 'list_sha256', 'reason_given', 'own_side'], AuditField::Clear);
    }

    protected $guarded = [];

    protected $hidden = ['diagnosis_enc', 'chief_complaint_enc', 'findings_enc', 'safety_facts_enc', 'patient_words_enc', 'record_words_enc', 'check_number_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'diagnosis_enc' => 'encrypted',
            'chief_complaint_enc' => 'encrypted',
            'findings_enc' => 'encrypted',
            'safety_facts_enc' => 'encrypted',
            'patient_words_enc' => 'encrypted',
            'record_words_enc' => 'encrypted',
            'check_number_enc' => 'encrypted',
            'record_hash' => Bytea::class,
            'seal' => Bytea::class,
            'cancelled_at' => 'immutable_datetime',
            'emptied_at' => 'immutable_datetime',
            'version_no' => 'integer',
            'follow_up_after_days' => 'integer',
            'video_seconds_at_sign' => 'integer',
            'content_hash' => Bytea::class,
            'signed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class, 'prescription_id');
    }

    /** @return HasMany<PrescriptionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class, 'version_id');
    }

    /** @return HasMany<PrescriptionTest, $this> */
    public function tests(): HasMany
    {
        return $this->hasMany(PrescriptionTest::class, 'version_id');
    }

    /** @return HasMany<PrescriptionWarning, $this> */
    public function warnings(): HasMany
    {
        return $this->hasMany(PrescriptionWarning::class, 'version_id');
    }

    /** @return HasMany<PrescriptionShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(PrescriptionShare::class, 'version_id');
    }

    /** @return HasOne<PrescriptionStart, $this> "I have the medicine" */
    public function start(): HasOne
    {
        return $this->hasOne(PrescriptionStart::class, 'version_id');
    }

    /** Since when this one does not count any more: cancelled, or replaced by the signature of the next one. Null: it counts. */
    public function endedAt(): ?CarbonImmutable
    {
        return match ($this->status) {
            'cancelled' => $this->cancelled_at,
            'superseded' => self::query()->where('prescription_id', $this->prescription_id)->where('version_no', '>', $this->version_no)
                ->whereNotNull('signed_at')->orderBy('version_no')->first()?->signed_at,
            default => null,
        };
    }

    /** @return HasMany<FollowUpPlan, $this> */
    public function followUpPlans(): HasMany
    {
        return $this->hasMany(FollowUpPlan::class, 'version_id');
    }
}
