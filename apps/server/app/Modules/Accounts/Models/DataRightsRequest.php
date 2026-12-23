<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\DataRightsRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to export, correct or delete a person's data (spec/02 data_rights_requests, FR-ACC-11).
 * export_job_id points at a Foundation export job: a uuid attribute, not a relation (module rule).
 * `switched_off` (CR-28) means accepted and waiting: the person is off until `erase_after`, `users.closed_at` mirrors it.
 * `last_notice_to` holds the logins the last notice was handed over for (plan-WP-08 decision 51).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * The columns of migration 003090, which adds them in SQL:
 *
 * @property string|null $accepted_by
 * @property CarbonImmutable|null $switched_off_at
 * @property CarbonImmutable|null $erase_after
 * @property CarbonImmutable|null $last_notice_at
 * @property list<string>|null $last_notice_to
 * @property CarbonImmutable|null $stopped_at
 * @property string|null $stopped_by
 */
#[UseFactory(DataRightsRequestFactory::class)]
final class DataRightsRequest extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DataRightsRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'data_rights_requests';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'details_enc' => 'encrypted',
            'outcome_enc' => 'encrypted',
            'due_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'switched_off_at' => 'immutable_datetime',
            'erase_after' => 'immutable_datetime',
            'last_notice_at' => 'immutable_datetime',
            'last_notice_to' => PgArray::class,
            'stopped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * `corrected_fields`: the names of the profile fields a correction changed, never a value (review RW8D1, M5).
     * `erase_after` is a date of ours and `stopped_by` one word of decision 51, no fact about health.
     */
    public function auditFields(): array
    {
        return ['corrected_fields' => AuditField::Clear, 'erase_after' => AuditField::Clear, 'stopped_by' => AuditField::Clear];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
