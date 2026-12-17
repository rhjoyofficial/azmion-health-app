<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionShare;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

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
            // FK partners comes with WP-05 (plan-WP-04 decision 1): WP-05 replaces this with a real partner.
            'partner_id' => (string) Str::uuid7(),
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
