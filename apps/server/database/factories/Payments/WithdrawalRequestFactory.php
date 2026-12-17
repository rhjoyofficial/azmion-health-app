<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\WithdrawalRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a fresh doctor asks for 3,000 of 5,000 taka available (minimum 1,000). approved() adds the decision and
 * the approval entry (posting row 10) that plan-WP-04 R2 requires.
 *
 * @extends Factory<WithdrawalRequest>
 */
final class WithdrawalRequestFactory extends Factory
{
    protected $model = WithdrawalRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'amount_taka' => 3000,
            'available_at_request_taka' => 5000,
            'minimum_taka_snapshot' => 1000,
            'status' => 'requested',
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'decided_by' => User::factory(),
            'decided_at' => CarbonImmutable::now(),
            'approval_entry_id' => fn (): string => PatientDueFactory::sampleEntryId(EntryKind::PayoutApproved),
        ]);
    }
}
