<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Doctors\DoctorFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A doctor's profile (spec/02 doctors). A trigger keeps user_id on a 'doctor' login.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorFactory::class)]
final class Doctor extends Model
{
    /** @use HasFactory<DoctorFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctors';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['payout_account_enc'];

    /** The id is the public address of the profile: it must not tell when the doctor applied. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
