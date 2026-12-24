<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Database\Factories\Doctors\ScheduleExceptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Leave, a break, extra hours or a blocked window of a doctor (spec/02 schedule_exceptions, FR-DOC-04, FR-BKG-04).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
#[UseFactory(ScheduleExceptionFactory::class)]
final class ScheduleException extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<ScheduleExceptionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'schedule_exceptions';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'slot_minutes' => AuditField::Clear,
            'modes' => AuditField::Clear,
            'note' => AuditField::Personal,
        ];
    }

    /**
     * Route binding and lists. Staff who edit any schedule; a login sees its own.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY)) {
            return;
        }

        $query->whereIn('doctor_id', DoctorRows::ownIds($user));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'slot_minutes' => 'integer',
            'modes' => PgArray::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Speciality, $this> */
    public function speciality(): BelongsTo
    {
        return $this->belongsTo(Speciality::class, 'speciality_id');
    }
}
