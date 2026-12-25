<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Models\User;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\PapersToCheckAgain;
use Illuminate\Support\Facades\DB;

/**
 * The first step of the application form: who the doctor is (plan-WP-11 decisions 8 and 11). The form never says that a
 * BMDC number is taken: the reviewer sees the clash. Every save moves the day the draft is erased.
 *
 * An accepted document that carries a changed name or number waits for a reviewer again (PapersToCheckAgain).
 */
final class UpdateApplicationDraft
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly SampleMode $sample,
        private readonly AuditLogger $audit,
        private readonly PapersToCheckAgain $papers,
    ) {}

    /**
     * @param  array{full_name: string, title: string|null, sex: string, languages: list<string>, bio_bn: string|null, bio_en: string|null, contact_phone: string|null, bmdc_number: string}  $values
     *                                                                                                                                                                                                 the phone as BdPhone wrote it, the BMDC number as typed
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, array $values): void
    {
        $number = BmdcNumber::tryFrom($values['bmdc_number']) ?? throw new DoctorProblem(BmdcNumber::whyNot($values['bmdc_number']), 422, 'bmdc_number', 'doctors');
        $values['bmdc_number'] = $number->value;

        DB::transaction(function () use ($user, $values, $number): void {
            $doctor = $this->own->lockApplication($user);
            $claims = PapersToCheckAgain::identityChanges($doctor, $values['full_name'], $number);
            try {
                $this->sample->assertBmdcAllowed($values['bmdc_number'], $doctor->is_sample);
            } catch (SampleModeRefusal) {
                throw new DoctorProblem('bmdc_sample_only', 422, 'bmdc_number', 'doctors');
            }

            if ($doctor->languages === $values['languages']) {
                // PostgreSQL writes an array its own way, so an equal list would look changed.
                unset($values['languages']);
            }
            $doctor->fill($values);
            $changed = $doctor->getDirty();
            $before = array_intersect_key($doctor->getOriginal(), $changed);
            $doctor->save();
            ETag::touch('doctors', $doctor->id);
            if ($changed !== []) {
                $this->audit->audit('doctor.profile_updated', $doctor, $before, array_intersect_key($doctor->attributesToArray(), $changed));
            }
            $this->papers->reset($doctor, $claims);
        }, 3);
    }
}
