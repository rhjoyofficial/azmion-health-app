<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\MedicineFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One medicine of the imported list (spec/02 medicines, FHIR Medication, FR-RX-04, DR-19). Never deleted: an import
 * sets old rows inactive, because signed prescriptions point at them.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $brand_name
 * @property string $generic_name
 * @property string|null $strength
 * @property string $form
 * @property string|null $manufacturer
 * @property string|null $dar_number
 * @property string $import_batch_id
 * @property bool $is_active
 * @property bool $is_sample
 * @property CarbonImmutable|null $contents_closed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MedicineFactory::class)]
final class Medicine extends Model
{
    /** @use HasFactory<MedicineFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'medicines';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_sample' => 'boolean',
            'contents_closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MedicineImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(MedicineImportBatch::class, 'import_batch_id');
    }

    /** @return BelongsToMany<Ingredient, $this> */
    public function ingredients(): BelongsToMany
    {
        return $this->belongsToMany(Ingredient::class, 'medicine_ingredients', 'medicine_id', 'ingredient_id')->withPivot('strength');
    }
}
