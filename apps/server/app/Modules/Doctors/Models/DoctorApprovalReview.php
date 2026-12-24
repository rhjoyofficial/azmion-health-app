<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Doctors\DoctorApprovalReviewFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One approval decision on a doctor, with the checklist as ticked (spec/02 doctor_approval_reviews, FR-DOC-02).
 * APPEND-ONLY: the database refuses UPDATE, DELETE and TRUNCATE.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorApprovalReviewFactory::class)]
final class DoctorApprovalReview extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorApprovalReviewFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_approval_reviews';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'decision' => AuditField::Clear,
            'checklist' => AuditField::Personal,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'checklist' => 'array',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
