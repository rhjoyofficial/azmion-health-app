<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\IncidentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A patient-safety or service incident (spec/02 incidents, FHIR AdverseEvent, FR-ADM-10). Description, root cause
 * and actions are encrypted. consult_id and person_id point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $number
 * @property string $reported_by
 * @property string|null $consult_id
 * @property string|null $person_id
 * @property string|null $duty_shift_id
 * @property string|null $complaint_id
 * @property string|null $emergency_access_id
 * @property string $severity
 * @property string $category
 * @property string $description_enc
 * @property string $status
 * @property string|null $investigator_id
 * @property string|null $root_cause_enc
 * @property string|null $actions_enc
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(IncidentFactory::class)]
final class Incident extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<IncidentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'incidents';

    protected $guarded = [];

    protected $hidden = ['description_enc', 'root_cause_enc', 'actions_enc'];

    /** The number alone. What kind it was and how bad says something about a patient, so it stays hashed. */
    public function auditFields(): array
    {
        return ['number' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'description_enc' => 'encrypted',
            'root_cause_enc' => 'encrypted',
            'actions_enc' => 'encrypted',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<IncidentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(IncidentEvent::class, 'incident_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /** @return BelongsTo<User, $this> */
    public function investigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigator_id');
    }
}
