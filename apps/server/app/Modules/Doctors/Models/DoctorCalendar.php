<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one row of a doctor's calendar: the version of the weekly plan and how far slots are made (plan-WP-11 decision 31).
 * Read only through this model: Support\CalendarLock is what writes it. The key is the doctor.
 */
final class DoctorCalendar extends Model implements DeclaresAuditFields
{
    use ModuleRecord;

    protected $table = 'doctor_calendars';

    protected $guarded = [];

    protected $primaryKey = 'doctor_id';

    /**
     * The hours a doctor works are on the public page: the log keeps the plan as it was and as it is.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return ['blocks' => AuditField::Clear, 'effective_from' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'lock_seq' => 'integer',
            'generated_through' => 'immutable_date',
            'reconciled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }
}
