<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\ConsentRecordFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One consent given or withdrawn (spec/02 consent_records). APPEND-ONLY: the database refuses UPDATE, DELETE and
 * TRUNCATE. The current state per person and key is the view consent_current.
 * consult_id is a plain uuid until the consults table exists (WP-04); target_id is polymorphic.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $recorded_at
 */
#[UseFactory(ConsentRecordFactory::class)]
final class ConsentRecord extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<ConsentRecordFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'consent_records';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, AuditField> seen_by: the persons whose names stood beside the yes for a grown-up dependant (FamilySight) */
    public function auditFields(): array
    {
        return ['seen_by' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recording_offset_ms' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /** @return BelongsTo<ConsentDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class, 'consent_document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_user_id');
    }
}
