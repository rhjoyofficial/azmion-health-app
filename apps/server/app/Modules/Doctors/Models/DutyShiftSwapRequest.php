<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\DutyShiftSwapRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor asks to hand an own seat to a colleague or to give it up (plan-WP-11 decision 45). One open request per seat.
 * Every end of a seat closes its request through Support\SwapRequests; the answers and decisions are Actions.
 */
#[UseFactory(DutyShiftSwapRequestFactory::class)]
final class DutyShiftSwapRequest extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DutyShiftSwapRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'duty_shift_swap_requests';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'colleague_answer' => AuditField::Clear,
            'note' => AuditField::Personal,
            'decided_reason' => AuditField::Personal,
        ];
    }

    /**
     * Route binding and lists. Staff who manage the roster; the requester, the named colleague, and the supervisor of the shift.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return;
        }

        $own = DoctorRows::ownIds($user);
        $query->where(fn (Builder $q) => $q->where('requested_by', $user?->id)
            ->orWhereIn('to_doctor_id', $own)
            ->orWhereIn('duty_shift_id', DutyShiftMember::query()->select('duty_shift_id')
                ->where('role', MemberRole::Supervisor->value)->whereIn('doctor_id', DoctorRows::supervisingIds($user))));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'colleague_answered_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<DutyShift, $this> */
    public function dutyShift(): BelongsTo
    {
        return $this->belongsTo(DutyShift::class, 'duty_shift_id');
    }

    /** @return BelongsTo<DutyShiftMember, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(DutyShiftMember::class, 'duty_shift_member_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Doctor, $this> */
    public function colleague(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'to_doctor_id');
    }

    /** @return BelongsTo<Doctor, $this> */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'replaced_by_doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
