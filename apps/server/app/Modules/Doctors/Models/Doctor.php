<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Core\State\HasStateMachine;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\DoctorRows;
use Database\Factories\Doctors\DoctorFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A doctor's profile (spec/02 doctors). A trigger keeps user_id on a 'doctor' login.
 * `status` moves only through transitionTo(), which writes doctor_status_history (plan-WP-11 decision 7).
 * No other business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorFactory::class)]
final class Doctor extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorFactory> */
    use HasFactory, HasStateMachine, ModuleRecord;

    protected $table = 'doctors';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['payout_account_enc'];

    /** The id is the public address of the profile: it must not tell when the doctor applied. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * The BMDC number is public by rule and stands in clear (decision 8). A name, a number to call, the sex and free text
     * are kept as a hash: the log outlives an erased application. The payout account is encrypted, so it never appears.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return [
            'bmdc_number' => AuditField::Clear,
            'title' => AuditField::Clear,
            'languages' => AuditField::Clear,
            'credentials_valid_until' => AuditField::Clear,
            'reapply_allowed_from' => AuditField::Clear,
            'erase_after' => AuditField::Clear,
            'retention_override_by' => AuditField::Clear,
            'duty_roles' => AuditField::Clear,
            'old_phone_masked' => AuditField::Clear,
            'new_phone_masked' => AuditField::Clear,
            'full_name' => AuditField::Personal,
            'sex' => AuditField::Personal,
            'contact_phone' => AuditField::Personal,
            'bio_en' => AuditField::Personal,
            'bio_bn' => AuditField::Personal,
            'pending_bio_en' => AuditField::Personal,
            'pending_bio_bn' => AuditField::Personal,
        ];
    }

    /**
     * Route binding and lists. Staff with a key of a doctor screen see every row; a login sees its own.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, ...DoctorRows::ADMIN_SCREEN_KEYS)) {
            return;
        }

        $query->whereIn('id', DoctorRows::ownIds($user));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'languages' => PgArray::class,
            'is_bookable' => 'boolean',
            'approved_at' => 'immutable_datetime',
            'payout_account_enc' => 'encrypted',
            'payout_account_changed_at' => 'immutable_datetime',
            'is_sample' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'erased_at' => 'immutable_datetime',
            'credentials_valid_until' => 'immutable_date',
            'is_hidden' => 'boolean',
            'pending_submitted_at' => 'immutable_datetime',
            'phone_changed_at' => 'immutable_datetime',
            'second_step_reset_at' => 'immutable_datetime',
            'reapply_allowed_from' => 'immutable_datetime',
            'erase_after' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return array<string, list<string>> */
    public function statusTransitions(): array
    {
        return [
            DoctorStatus::Draft->value => [DoctorStatus::Applied->value],
            DoctorStatus::Applied->value => [
                DoctorStatus::UnderReview->value, DoctorStatus::Approved->value,
                DoctorStatus::Rejected->value, DoctorStatus::ChangesRequested->value,
            ],
            DoctorStatus::UnderReview->value => [
                DoctorStatus::Approved->value, DoctorStatus::Rejected->value, DoctorStatus::ChangesRequested->value,
            ],
            DoctorStatus::ChangesRequested->value => [DoctorStatus::Applied->value],
            // After the wait of decision 11, which the Action checks.
            DoctorStatus::Rejected->value => [DoctorStatus::Applied->value],
            DoctorStatus::Approved->value => [DoctorStatus::Suspended->value, DoctorStatus::Left->value],
            DoctorStatus::Suspended->value => [DoctorStatus::Approved->value, DoctorStatus::Left->value],
            // Left is final.
        ];
    }

    public function statusHistoryTable(): string
    {
        return 'doctor_status_history';
    }

    /**
     * A real doctor starts as a draft and nothing else. Sample doctors and test factories may start anywhere.
     *
     * @return list<string>
     */
    public function initialStatuses(): array
    {
        return $this->is_sample === true ? DoctorStatus::values() : [DoctorStatus::Draft->value];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<DoctorQualification, $this> */
    public function qualifications(): HasMany
    {
        return $this->hasMany(DoctorQualification::class, 'doctor_id');
    }

    /** @return HasMany<DoctorCredential, $this> */
    public function credentials(): HasMany
    {
        return $this->hasMany(DoctorCredential::class, 'doctor_id');
    }

    /** @return HasMany<DoctorApprovalReview, $this> */
    public function approvalReviews(): HasMany
    {
        return $this->hasMany(DoctorApprovalReview::class, 'doctor_id');
    }

    /** @return BelongsToMany<Speciality, $this, DoctorSpeciality, 'link'> */
    public function specialities(): BelongsToMany
    {
        return $this->belongsToMany(Speciality::class, 'doctor_specialities', 'doctor_id', 'speciality_id')
            ->using(DoctorSpeciality::class)
            ->as('link')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    /** @return HasMany<DoctorStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(DoctorStatusHistory::class, 'doctor_id');
    }

    /** @return HasMany<DoctorConsentRecord, $this> */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(DoctorConsentRecord::class, 'doctor_id');
    }

    /** @return HasOne<DoctorCalendar, $this> */
    public function calendar(): HasOne
    {
        return $this->hasOne(DoctorCalendar::class, 'doctor_id');
    }

    /** @return HasMany<ScheduleTemplate, $this> */
    public function scheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class, 'doctor_id');
    }

    /** @return HasMany<ScheduleException, $this> */
    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class, 'doctor_id');
    }

    /** @return HasMany<Slot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class, 'doctor_id');
    }

    /** @return HasMany<DutyShiftMember, $this> */
    public function dutyShiftMemberships(): HasMany
    {
        return $this->hasMany(DutyShiftMember::class, 'doctor_id');
    }
}
