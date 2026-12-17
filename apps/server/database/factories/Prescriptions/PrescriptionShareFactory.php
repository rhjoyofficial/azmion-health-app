<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionShare;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Services\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a signed version shared with a pharmacy on the patient's own consent record.
 *
 * @extends Factory<PrescriptionShare>
 */
final class PrescriptionShareFactory extends Factory
{
    protected $model = PrescriptionShare::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'version_id' => PrescriptionVersion::factory()->signed(),
            'partner_id' => fn (): string => (string) Partner::factory()->kind('pharmacy')->create()->getKey(),
            'consent_record_id' => fn (array $attributes) => ConsentRecord::factory()->create([
                'person_id' => Prescription::query()
                    ->whereKey(PrescriptionVersion::query()->whereKey($attributes['version_id'])->value('prescription_id'))
                    ->value('person_id'),
            ])->id,
            'shared_by' => User::factory(),
            'shared_at' => CarbonImmutable::now(),
            'service_order_id' => null,
        ];
    }
}
