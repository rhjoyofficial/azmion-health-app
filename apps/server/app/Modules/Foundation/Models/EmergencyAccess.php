<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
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
 */
#[UseFactory(EmergencyAccessFactory::class)]
final class EmergencyAccess extends Model
{
    /** @use HasFactory<EmergencyAccessFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'emergency_accesses';

    protected $guarded = [];

    // Append-only except the review columns: no updated_at column.
    public const UPDATED_AT = null;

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
