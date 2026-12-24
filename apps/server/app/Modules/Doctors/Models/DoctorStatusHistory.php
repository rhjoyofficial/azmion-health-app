<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move of a doctor's status, written by HasStateMachine and by nothing else (plan-WP-11 decision 7).
 * APPEND-ONLY: the database refuses UPDATE and TRUNCATE, and DELETE but for the sample reset.
 */
final class DoctorStatusHistory extends Model
{
    use ModuleRecord;

    protected $table = 'doctor_status_history';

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

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
