<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: one tablet morning and night after food for five days, on list O, in a new draft version.
 *
 * @extends Factory<PrescriptionItem>
 */
final class PrescriptionItemFactory extends Factory
{
    protected $model = PrescriptionItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'version_id' => PrescriptionVersion::factory(),
            'medicine_id' => null,
            'name_snapshot' => fn (array $attributes): string => $attributes['medicine_id'] === null ? 'TYPED SAMPLE'
                : mb_strtoupper((string) Medicine::query()->whereKey($attributes['medicine_id'])->value('brand_name')),
            'generic_snapshot' => 'paracetamol',
            'strength' => '500 mg',
            'dose' => '1+0+1',
            'schedule_kind' => 'marks',
            'dose_unit' => 'tablet',
            'route' => 'oral',
            'duration_days' => 5,
            'timing_kind' => 'after_food',
            'timing_minutes' => null,
            'dose_morning' => '1.0',
            'dose_noon' => '0.0',
            'dose_night' => '1.0',
            'list_tag_snapshot' => 'O',
            'prior_evidence_vault_item_id' => null,
            'prior_evidence_confirmed' => false,
            'sort' => 1,
        ];
    }

    /** The contents of its medicine; of a typed line the ones its generic name says. */
    public function configure(): static
    {
        return $this->afterCreating(function (PrescriptionItem $item): void {
            $contents = $item->medicine_id === null ? IngredientFactory::named($item->generic_snapshot ?? 'paracetamol')
                : DB::table('medicine_ingredients')->where('medicine_id', $item->medicine_id)->pluck('ingredient_id')->all();
            foreach ($contents as $ingredientId) {
                DB::table('prescription_item_ingredients')->insert(['item_id' => $item->id, 'version_id' => $item->version_id, 'ingredient_id' => $ingredientId]);
            }
        });
    }
}
