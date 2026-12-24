<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Core\State\HasStateMachine;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\DutyShiftMemberFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A doctor on a duty shift (spec/02 duty_shift_members). The database refuses a member whose shift overlaps one of
 * the doctor's held or booked slots (RT-27), and a second supervisor on one shift.
 * `availability` moves only through transitionTo(), which writes duty_status_events (plan-WP-11 decision 43).
 * No other business rule here; the module's Actions own the rules.
 */
#[UseFactory(DutyShiftMemberFactory::class)]
final class DutyShiftMember extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DutyShiftMemberFactory> */
    use HasFactory, HasStateMachine, ModuleRecord;

    protected $table = 'duty_shift_members';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'role' => AuditField::Clear,
            'availability' => AuditField::Clear,
        ];
    }

    /**
     * Route binding and lists. Who manages the roster; a doctor sees the seats of the shifts that doctor may see.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return;
        }

        $query->whereIn('duty_shift_id', DutyShift::query()->select('id')->visibleTo($user));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'checked_in_at' => 'immutable_datetime',
            'checked_out_at' => 'immutable_datetime',
            'last_assigned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Busy is set and ended by the system only, while the doctor is in a consult: the Action refuses it to the doctor.
     *
     * @return array<string, list<string>>
     */
    public function statusTransitions(): array
    {
        return [
            DutyAvailability::Off->value => [DutyAvailability::Available->value],
            DutyAvailability::Available->value => [
                DutyAvailability::Away->value, DutyAvailability::Off->value, DutyAvailability::Busy->value,
            ],
            DutyAvailability::Away->value => [DutyAvailability::Available->value, DutyAvailability::Off->value],
            DutyAvailability::Busy->value => [
                DutyAvailability::Available->value, DutyAvailability::Away->value, DutyAvailability::Off->value,
            ],
        ];
    }

    public function statusHistoryTable(): string
    {
        return 'duty_status_events';
    }

    public function statusColumn(): string
    {
        return 'availability';
    }

    /** @return HasMany<DutyStatusEvent, $this> */
    public function statusEvents(): HasMany
    {
        return $this->hasMany(DutyStatusEvent::class, 'duty_shift_member_id');
    }

    /** @return BelongsTo<DutyShift, $this> */
    public function dutyShift(): BelongsTo
    {
        return $this->belongsTo(DutyShift::class, 'duty_shift_id');
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }
}
