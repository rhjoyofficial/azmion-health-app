<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the duty status of a seat, written by HasStateMachine and by nothing else (plan-WP-11 decision 43): what a
 * shift's worked time and a dispute read. APPEND-ONLY, as doctor_status_history.
 */
final class DutyStatusEvent extends Model
{
    use ModuleRecord;

    protected $table = 'duty_status_events';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'changed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<DutyShiftMember, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(DutyShiftMember::class, 'duty_shift_member_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
