<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\EmergencyAccessFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A duty doctor's or supervisor's emergency opening of a patient's record (spec/02 emergency_accesses, FR-FND-14,
 * RT-04). APPEND-ONLY except the review: the database refuses DELETE and TRUNCATE, and an UPDATE may only fill
 * reviewed_by, reviewed_at, review_outcome, review_note_enc and patient_notified_at, each once.
 * person_id points at an Accounts person: a uuid attribute, not a relation (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $actor_role
 * @property string $person_id
 * @property string $context_type
 * @property string $context_id
 * @property string $reason
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $admin_alerted_at
 * @property CarbonImmutable|null $patient_notified_at
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $review_outcome
 * @property string|null $review_note_enc
 */
#[UseFactory(EmergencyAccessFactory::class)]
final class EmergencyAccess extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<EmergencyAccessFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'emergency_accesses';

    protected $guarded = [];

    // Append-only except the review columns: no updated_at column.
    public const UPDATED_AT = null;

    /** Words of the program and the number of an incident. The reason and the note are never given to the audit log. */
    public function auditFields(): array
    {
        return ['actor_role' => AuditField::Clear, 'context_type' => AuditField::Clear, 'review_outcome' => AuditField::Clear, 'incident' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'review_note_enc' => 'encrypted',
            'opened_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'admin_alerted_at' => 'immutable_datetime',
            'patient_notified_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
