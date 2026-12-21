<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Support\RuleSetFixtures;

/**
 * Default: version 1 of a new prescription, a draft with a diagnosis, checked against the active medicine rule set
 * (made in sample mode when there is none). A version is always created as a draft (database rule); signed()
 * signs it right after, the way the SignAction will.
 *
 * @extends Factory<PrescriptionVersion>
 */
final class PrescriptionVersionFactory extends Factory
{
    protected $model = PrescriptionVersion::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'prescription_id' => Prescription::factory(),
            'version_no' => 1,
            'status' => 'draft',
            'diagnosis_enc' => 'Acute viral fever',
            'advice_bn' => 'Drink plenty of water.',
            'rule_set_id' => fn (): string => self::activeRuleSetId(),
            'paper_size' => 'A4',
        ];
    }

    /** Signed right after creation by the prescription's own doctor. */
    public function signed(): static
    {
        return $this->afterCreating(function (PrescriptionVersion $version): void {
            $version->update(self::signature($version));
        });
    }

    /**
     * The columns the signing update writes: the prescription's doctor, a logged-in session of that doctor, a 32-byte
     * content hash and the mode snapshot (RT-32).
     *
     * @return array<string, mixed>
     */
    public static function signature(PrescriptionVersion $version): array
    {
        $doctorId = (string) Prescription::query()->whereKey($version->prescription_id)->value('doctor_id');

        return [
            'status' => 'signed',
            'signed_at' => CarbonImmutable::now(),
            'signed_by_doctor_id' => $doctorId,
            'signed_device_session_id' => DeviceSession::factory()->create([
                'user_id' => Doctor::query()->whereKey($doctorId)->value('user_id'),
                'app' => 'doctor_app',
            ])->id,
            'signature_method' => 'session',
            'content_hash' => random_bytes(32),
            'mode_at_sign' => 'video',
            'video_seconds_at_sign' => 600,
        ];
    }

    /**
     * The active medicine_rules rule set; one (with one entry) is made in sample mode when none is active, through the
     * one test helper, since a rule set is inserted only as a draft and published only with entries (plan-WP-09
     * decision 17).
     */
    public static function activeRuleSetId(): string
    {
        return RuleSetFixtures::currentActiveSet(RuleSetKind::MedicineRules);
    }
}
