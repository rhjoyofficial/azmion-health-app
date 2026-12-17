<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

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
            'name_snapshot' => 'NAPA',
            'generic_snapshot' => 'paracetamol',
            'strength' => '500 mg',
            'dose' => '1-0-1',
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
}
