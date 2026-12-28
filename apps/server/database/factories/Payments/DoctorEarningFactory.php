<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Ledger\EntryKind;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\DoctorEarning;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 400 taka earned with a fresh booking, not released.
 *
 * @extends Factory<DoctorEarning>
 */
final class DoctorEarningFactory extends Factory
{
    protected $model = DoctorEarning::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'kind' => 'consult',
            'booking_id' => Booking::factory(),
            'share_taka' => 400,
            'earned_at' => fn () => CarbonImmutable::now(),
            'posted_entry_id' => fn (): string => PatientDueFactory::sampleEntryId(EntryKind::FeeSplit),
        ];
    }
}
