<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionWarningFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A warning raised while writing a prescription version (spec/02 prescription_warnings, FHIR DetectedIssue,
 * FR-RX-05). Its item is an item of the same version (composite FK).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property string $kind
 * @property string $code
 * @property string|null $item_id
 * @property string $detail_enc
 * @property string $severity
 * @property bool $acknowledged_by_doctor
 * @property string|null $override_reason_enc
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionWarningFactory::class)]
final class PrescriptionWarning extends Model
{
    /** @use HasFactory<PrescriptionWarningFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_warnings';

    protected $guarded = [];

    protected $hidden = ['detail_enc', 'override_reason_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'detail_enc' => 'encrypted',
            'override_reason_enc' => 'encrypted',
            'acknowledged_by_doctor' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PrescriptionVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PrescriptionVersion::class, 'version_id');
    }

    /** @return HasOne<PrescriptionPrivateWarning, $this> only WarningRows reads it, for the doctor who writes */
    public function privateWarning(): HasOne
    {
        return $this->hasOne(PrescriptionPrivateWarning::class, 'warning_id');
    }

    /** @return BelongsTo<PrescriptionItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PrescriptionItem::class, 'item_id');
    }
}
