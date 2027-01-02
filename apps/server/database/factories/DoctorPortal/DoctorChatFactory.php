<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\DoctorChat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a free chat sent on from the AI helper by a fresh patient, waiting for a doctor, answer due in two hours.
 * The id is made here, so that a test can name the chat before the row exists.
 *
 * @extends Factory<DoctorChat>
 */
final class DoctorChatFactory extends Factory
{
    protected $model = DoctorChat::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (): string => (string) Str::uuid7(),
            'person_id' => Person::factory(),
            'origin' => 'ai_helper',
            'consult_id' => null,
            'status' => 'waiting',
            'assigned_doctor_id' => null,
            'assigned_at' => null,
            'answered_at' => null,
            'sla_due_at' => CarbonImmutable::now()->addHours(2),
            'ai_chat_session_id' => null,
            'fee_taka' => 0,
            'checkout_id' => null,
            'pay_by' => null,
        ];
    }

    /** A chat with a fee: born awaiting payment; the basket comes from the checkout and is written on it when it is paid. */
    public function withFee(int $fee = 100): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'awaiting_payment',
            'fee_taka' => $fee,
            'pay_by' => CarbonImmutable::now()->addMinutes(15),
        ]);
    }

    /** A report follow-up in the free window: it names a consult of the same patient. */
    public function reportFollowup(): static
    {
        return $this->state(fn (array $attributes) => [
            'origin' => 'report_followup',
            'consult_id' => fn (array $attributes) => Consult::factory()->create([
                'booking_id' => Booking::factory()->create(['person_id' => $attributes['person_id']])->id,
            ])->id,
        ]);
    }
}
