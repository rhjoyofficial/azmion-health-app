<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the patient did not join a 500 taka booking and the whole fee is kept; no refund or ledger entry yet.
 *
 * @extends Factory<NoShowRecord>
 */
final class NoShowRecordFactory extends Factory
{
    protected $model = NoShowRecord::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'party' => 'patient',
            'detected_at' => CarbonImmutable::now(),
            // Setting keys of spec/08 section 2.4.
            'rule_snapshot' => ['noshow.patient_grace_minutes' => 10, 'noshow.patient_fee_kept_bp' => 10000],
            'fee_taka' => 500,
            'refund_id' => null,
            'journal_entry_id' => null,
        ];
    }
}
