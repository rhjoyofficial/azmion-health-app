<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Database\Factories\Doctors\DoctorQualificationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A degree on a doctor's profile (spec/02 doctor_qualifications).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorQualificationFactory::class)]
final class DoctorQualification extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorQualificationFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_qualifications';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'degree' => AuditField::Clear,
            'institute' => AuditField::Clear,
            'year' => AuditField::Clear,
            'sort' => AuditField::Clear,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'sort' => 'integer',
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
