<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: the consult made together with a fresh scheduled booking (RT-31), waiting for payment, with the booking's
 * patient, doctor and label, recording audio + video by default and no AI listening.
 *
 * @extends Factory<Consult>
 */
final class ConsultFactory extends Factory
{
    protected $model = Consult::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'person_id' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('person_id'),
            'doctor_id' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('doctor_id'),
            'mode' => 'video',
            'label' => fn (array $attributes) => Booking::query()->whereKey($attributes['booking_id'])->value('label'),
            'status' => 'pending_payment',
            'video_seconds' => 0,
            'recording_mode' => 'audio_video',
            'recording_mode_source' => 'default',
            'ai_listening_allowed' => false,
        ];
    }

    /** Paid and waiting for the doctor. */
    public function waiting(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'waiting']);
    }

    /** The call has started: it needs the patient's consent record (FR-ACC-07). */
    public function inProgress(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'in_progress',
            'started_at' => CarbonImmutable::now(),
            'consent_record_id' => fn (array $attributes) => ConsentRecord::factory()->create(['person_id' => $attributes['person_id']])->id,
        ]);
    }

    /** Held to its end and closed by its doctor, who wrote no prescription and said why. */
    public function closed(): static
    {
        return $this->inProgress()->state(fn (array $attributes) => [
            'status' => 'closed',
            'started_at' => CarbonImmutable::now()->subMinutes(30),
            'ended_at' => CarbonImmutable::now()->subMinutes(18),
            'closed_at' => CarbonImmutable::now()->subMinutes(15),
            'checklist_done_at' => CarbonImmutable::now()->subMinutes(15),
            'video_seconds' => 720,
            'close_kind' => 'no_prescription',
            'close_reason_enc' => 'Advice was enough.',
            'closed_by' => fn (array $attributes) => DB::table('doctors')->where('id', $attributes['doctor_id'])->value('user_id') ?? User::factory()->kind('doctor')->create()->id,
        ]);
    }
}
