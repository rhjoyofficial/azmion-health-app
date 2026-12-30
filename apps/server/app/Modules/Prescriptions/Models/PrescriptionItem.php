<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\Casts\PgIntegers;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One medicine line of a prescription version (spec/02 prescription_items, FHIR MedicationRequest, FR-RX-01, 14):
 * name in BMDC capitals, dose marks for the pictograms. prior_evidence_vault_item_id points at the Vault module:
 * a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property string|null $medicine_id
 * @property string $name_snapshot
 * @property string|null $generic_snapshot
 * @property string|null $strength
 * @property string $dose
 * @property string $route
 * @property int|null $duration_days
 * @property string|null $instructions_bn
 * @property string|null $timing_kind
 * @property int|null $timing_minutes
 * @property string|null $dose_morning
 * @property string|null $dose_noon
 * @property string|null $dose_night
 * @property string $schedule_kind
 * @property string $dose_unit
 * @property string|null $dose_amount
 * @property int|null $every_hours
 * @property int|null $step_days
 * @property list<int>|null $week_days
 * @property int|null $month_day
 * @property string|null $max_per_day
 * @property int|null $times_total
 * @property bool $until_next_visit
 * @property string|null $continues_item_id
 * @property bool $own_words_agree
 * @property string $list_tag_snapshot
 * @property string|null $prior_evidence_vault_item_id
 * @property bool $prior_evidence_confirmed
 * @property int $sort
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionItemFactory::class)]
final class PrescriptionItem extends Model
{
    /** @use HasFactory<PrescriptionItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_items';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duration_days' => 'integer',
            'timing_minutes' => 'integer',
            'dose_morning' => 'decimal:1',
            'dose_noon' => 'decimal:1',
            'dose_night' => 'decimal:1',
            'dose_amount' => 'decimal:1',
            'every_hours' => 'integer',
            'step_days' => 'integer',
            'week_days' => PgIntegers::class,
            'month_day' => 'integer',
            'max_per_day' => 'decimal:1',
            'times_total' => 'integer',
            'until_next_visit' => 'boolean',
            'own_words_agree' => 'boolean',
            'prior_evidence_confirmed' => 'boolean',
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PrescriptionVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PrescriptionVersion::class, 'version_id');
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class, 'medicine_id');
    }

    /** @return BelongsToMany<Ingredient, $this> */
    public function ingredients(): BelongsToMany
    {
        return $this->belongsToMany(Ingredient::class, 'prescription_item_ingredients', 'item_id', 'ingredient_id');
    }

    /** @return HasMany<PrescriptionWarning, $this> */
    public function warnings(): HasMany
    {
        return $this->hasMany(PrescriptionWarning::class, 'item_id');
    }

    /** @return HasMany<MedicationReminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(MedicationReminder::class, 'prescription_item_id');
    }
}
