<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\Observation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a normal serum potassium value the patient typed in from a report, with the report's own range.
 *
 * @extends Factory<Observation>
 */
final class ObservationFactory extends Factory
{
    protected $model = Observation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'code' => 'potassium',
            'label' => 'Potassium',
            'value_num' => '4.2000',
            'value_text' => null,
            'unit' => 'mmol/L',
            'ref_low' => '3.5000',
            'ref_high' => '5.1000',
            'source' => 'report',
            'vault_item_id' => null,
            'observed_at' => now(),
            'entered_by' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'is_critical' => false,
            'danger_check' => 'checked',
            'folded_into_alert_id' => null,
            'deleted_at' => null,
        ];
    }

    /** A potassium value past the default critical limit. */
    public function critical(): static
    {
        return $this->state(fn (array $attributes) => ['value_num' => '7.1000', 'is_critical' => true]);
    }
}
