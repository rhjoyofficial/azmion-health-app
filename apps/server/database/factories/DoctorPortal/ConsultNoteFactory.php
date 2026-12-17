<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\ConsultNote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the unsigned first version of a SOAP note on a fresh consult.
 *
 * @extends Factory<ConsultNote>
 */
final class ConsultNoteFactory extends Factory
{
    protected $model = ConsultNote::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory(),
            'version_no' => 1,
            'subjective_enc' => 'Fever for three days.',
            'objective_enc' => 'Temperature 38.5 C.',
            'assessment_enc' => 'Viral fever.',
            'plan_enc' => 'Paracetamol, fluids, review in three days.',
            'signed_at' => null,
            'signed_by_doctor_id' => null,
            'ai_draft_id' => null,
            'amend_reason' => null,
        ];
    }

    /**
     * The columns the signing update writes: now, by the consult's own doctor.
     *
     * @return array{signed_at: CarbonImmutable, signed_by_doctor_id: string}
     */
    public static function signature(ConsultNote $note): array
    {
        return [
            'signed_at' => CarbonImmutable::now(),
            'signed_by_doctor_id' => (string) Consult::query()->whereKey($note->getAttribute('consult_id'))->value('doctor_id'),
        ];
    }
}
