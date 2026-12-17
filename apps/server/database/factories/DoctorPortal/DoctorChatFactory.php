<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Payments\Models\Checkout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a free chat sent on from the AI helper by a fresh patient, waiting for a doctor, answer due in two hours.
 * The id is made here, so a checkout can name the chat as its purpose before the chat row exists (withFee()).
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
        ];
    }

    /** A chat with a fee: born awaiting payment, with an open checkout of the same person whose purpose is this chat. */
    public function withFee(int $fee = 100): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'awaiting_payment',
            'fee_taka' => $fee,
            'checkout_id' => fn (array $attributes) => Checkout::factory()->create([
                'person_id' => $attributes['person_id'],
                'purpose_type' => 'doctor_chat',
                'purpose_id' => $attributes['id'],
                'subtotal_taka' => $fee,
                'total_taka' => $fee,
            ])->id,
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
