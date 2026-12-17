<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\Observation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a critical potassium value just raised, not yet assigned or acknowledged. No duty shift, doctor, chat or
 * follow-up booking yet (doctor_chat_id points at WP-05 and stays NULL).
 *
 * @extends Factory<CriticalAlert>
 */
final class CriticalAlertFactory extends Factory
{
    protected $model = CriticalAlert::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'observation_id' => Observation::factory()->critical(),
            'rule_id' => CriticalValueRule::factory(),
            'raised_at' => now(),
            'duty_shift_id' => null,
            'assigned_doctor_id' => null,
            'acknowledged_at' => null,
            'outcome' => null,
            'outcome_note_enc' => null,
            'doctor_chat_id' => null,
            'followup_booking_id' => null,
            'escalated_at' => null,
            'escalation' => null,
        ];
    }

    /** Acknowledged by the duty doctor, who called the patient. */
    public function handled(string $note = 'Called the patient, advised a repeat test today.'): static
    {
        return $this->state(fn (array $attributes) => [
            'acknowledged_at' => now(),
            'outcome' => 'contacted_patient',
            'outcome_note_enc' => $note,
        ]);
    }
}
