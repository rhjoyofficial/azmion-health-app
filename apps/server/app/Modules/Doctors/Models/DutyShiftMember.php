<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Doctors\DutyShiftMemberFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor on a duty shift (spec/02 duty_shift_members). The database refuses a member whose shift overlaps one of
 * the doctor's held or booked slots (RT-27), and a second supervisor on one shift.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DutyShiftMemberFactory::class)]
final class DutyShiftMember extends Model
{
    /** @use HasFactory<DutyShiftMemberFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'duty_shift_members';

    protected $guarded = [];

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
