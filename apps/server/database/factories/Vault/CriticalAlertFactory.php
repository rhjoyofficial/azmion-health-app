<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Support\RuleSetFixtures;

/**
 * Default: a critical potassium value just raised, not yet assigned or acknowledged. No duty shift, doctor, chat or
 * follow-up booking yet (doctor_chat_id points at WP-05 and stays NULL). The rule is one of the ACTIVE critical_values
 * set (made with the potassium entry when there is none): the database raises an alert only from the active list
 * (plan-WP-09 decision 16).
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
            'rule_id' => fn (): string => RuleSetFixtures::activeEntryId(RuleSetKind::CriticalValues),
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

    /** In the hands of the doctor who took it first. */
    public function taken(?string $doctorId = null): static
    {
        return $this->state(function (array $attributes) use ($doctorId): array {
            $doctorId ??= Doctor::factory()->create()->id;

            return ['acknowledged_at' => now(), 'acknowledged_by' => $doctorId, 'assigned_doctor_id' => $doctorId];
        });
    }

    /** Taken by the duty doctor, who called the patient. */
    public function handled(string $note = 'Called the patient, advised a repeat test today.'): static
    {
        return $this->taken()->state(fn (array $attributes) => [
            'outcome' => 'contacted_patient',
            'outcome_note_enc' => $note,
            'outcome_at' => now(),
            'outcome_by' => User::factory(),
        ]);
    }
}
