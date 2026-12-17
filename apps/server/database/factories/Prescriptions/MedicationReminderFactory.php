<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: active reminders at 08:00 and 20:00 for five days, for an item of a version signed right after the item
 * was written, for the prescription's own patient.
 *
 * @extends Factory<MedicationReminder>
 */
final class MedicationReminderFactory extends Factory
{
    protected $model = MedicationReminder::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'prescription_item_id' => function (): string {
                $item = PrescriptionItem::factory()->create();
                $version = PrescriptionVersion::query()->whereKey($item->version_id)->firstOrFail();
                $version->update(PrescriptionVersionFactory::signature($version));

                return $item->id;
            },
            'person_id' => fn (array $attributes) => Prescription::query()
                ->whereKey(PrescriptionVersion::query()
                    ->whereKey(PrescriptionItem::query()->whereKey($attributes['prescription_item_id'])->value('version_id'))
                    ->value('prescription_id'))
                ->value('person_id'),
            'times_local' => ['08:00', '20:00'],
            'starts_on' => CarbonImmutable::now()->toDateString(),
            'ends_on' => CarbonImmutable::now()->addDays(5)->toDateString(),
            'is_active' => true,
            'paused_by' => null,
        ];
    }
}
