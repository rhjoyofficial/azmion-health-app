<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Vault\ObservationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One measured value (spec/02 observations, FR-VLT-07 to 09; FHIR Observation): a lab value or a wellness reading.
 * value_num and the report's own range are plain (a rule and a chart read them, RT-20) and come back as decimal
 * strings, so no float rounding touches a lab value. person_id points at Accounts: uuid attribute, not a relation.
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string|null $value_num
 * @property string|null $ref_low
 * @property string|null $ref_high
 * @property CarbonImmutable $observed_at
 * @property bool $is_critical
 * @property string|null $danger_check what became of the check when it was saved (018010)
 * @property string|null $folded_into_alert_id (018010)
 * @property CarbonImmutable|null $deleted_at (018010)
 */
#[UseFactory(ObservationFactory::class)]
final class Observation extends Model
{
    /** @use HasFactory<ObservationFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'observations';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value_num' => 'decimal:4',
            'ref_low' => 'decimal:4',
            'ref_high' => 'decimal:4',
            'is_critical' => 'boolean',
            'observed_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<VaultItem, $this> */
    public function vaultItem(): BelongsTo
    {
        return $this->belongsTo(VaultItem::class, 'vault_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    /** @return BelongsTo<CriticalAlert, $this> the waiting alert this value joined (plan-WP-18 decision 28) */
    public function foldedInto(): BelongsTo
    {
        return $this->belongsTo(CriticalAlert::class, 'folded_into_alert_id');
    }

    /** @return HasOne<CriticalAlert, $this> */
    public function criticalAlert(): HasOne
    {
        return $this->hasOne(CriticalAlert::class, 'observation_id');
    }
}
