<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Support\Models\SupportTask;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the booking's own doctor cancels a fresh scheduled booking, with its care-call task. The id is made here,
 * so a refund or a fee-difference checkout can name the intervention before the row exists.
 *
 * @extends Factory<BookingIntervention>
 */
final class BookingInterventionFactory extends Factory
{
    protected $model = BookingIntervention::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (): string => (string) Str::uuid7(),
            'booking_id' => Booking::factory(),
            'doctor_id' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('doctor_id'),
            'action' => 'cancel',
            'reason' => 'Doctor is unwell today',
            'new_doctor_id' => null,
            'new_slot_id' => null,
            'new_booking_id' => null,
            'old_fee_taka' => null,
            'new_fee_taka' => null,
            'fee_difference_taka' => null,
            'patient_decision' => 'not_needed',
            'decision_due_at' => null,
            'decided_at' => null,
            'settlement' => null,
            'fee_difference_checkout_id' => null,
            'refund_id' => null,
            'patient_due_id' => null,
            'notification_id' => null,
            // The doctor's own login, in a tap of its own.
            'acted_by_user_id' => fn (array $attributes) => Doctor::query()->whereKey($attributes['doctor_id'])->value('user_id') ?? User::factory(),
            'once_key' => fn (): string => (string) Str::uuid7(),
            'old_start' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->first()->scheduled_start ?? CarbonImmutable::now(),
            'new_start' => null,
            'support_task_id' => fn (array $attributes) => SupportTask::factory()->create([
                'booking_id' => $attributes['booking_id'],
                'person_id' => Booking::query()->whereKey($attributes['booking_id'])->value('person_id'),
            ])->id,
        ];
    }

    /**
     * A pass to another doctor. Dearer (new fee above old): waits for the patient, decision due in 30 minutes.
     * Same price or cheaper: no decision needed.
     */
    public function pass(int $oldFee = 500, int $newFee = 700): static
    {
        $dearer = $newFee > $oldFee;

        return $this->state(fn (array $attributes) => [
            'action' => 'pass',
            'new_start' => fn (array $attributes) => $attributes['old_start'],
            'new_doctor_id' => Doctor::factory(),
            'old_fee_taka' => $oldFee,
            'new_fee_taka' => $newFee,
            'fee_difference_taka' => $newFee - $oldFee,
            'patient_decision' => $dearer ? 'pending' : 'not_needed',
            'decision_due_at' => $dearer ? CarbonImmutable::now()->addMinutes(30) : null,
        ]);
    }

    /**
     * A reschedule to another slot of the same doctor. The new slot starts a day after the last slot the doctor
     * already has: the database refuses overlapping live slots of one doctor, and a random time met the booking's
     * own slot about once in 300 runs.
     */
    public function reschedule(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => 'reschedule',
            'new_slot_id' => function (array $attributes): string {
                $lastEnd = Slot::query()->where('doctor_id', $attributes['doctor_id'])->max('ends_at');
                $start = CarbonImmutable::parse($lastEnd ?? CarbonImmutable::now())->addDay();

                return Slot::factory()->at($start)->create(['doctor_id' => $attributes['doctor_id']])->id;
            },
            'new_start' => fn (array $attributes) => Slot::query()->whereKey($attributes['new_slot_id'])->first()->starts_at ?? CarbonImmutable::now()->addDay(),
        ]);
    }
}
