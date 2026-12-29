<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Checks\CheckPrescription;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Calls\Models\Consult;
use App\Core\Settings\SettingsService;

/** One way for the preview and for the signature: check, then build the words, then one hash over both parts (plan-WP-17 decisions 9, 20 and 22). */
final class PrepareWords
{
    public function __construct(
        private readonly CheckPrescription $checker,
        private readonly WarningRows $warnings,
        private readonly WordsBuilder $builder,
        private readonly PrescriptionWords $words,
        private readonly SettingsService $settings,
        private readonly BirthDate $births,
    ) {}

    public function of(Prescription $prescription, PrescriptionVersion $version, Consult $consult): Prepared
    {
        $answers = $this->warnings->answers($version);
        $result = $this->checker->check($version, $prescription, $consult);
        $patient = $this->builder->patient($prescription, $version, $consult);
        $patientBytes = $this->words->patientBytes($patient);
        $recordBytes = $this->words->recordBytes($this->builder->record($prescription, $version, $result, $answers));
        $facts = SafetyFacts::fromJson($version->safety_facts_enc);

        return new Prepared($result, $answers, $facts->missing($this->asked($prescription->person_id, $facts)), $patient, $patientBytes, $recordBytes,
            $this->words->wordsHash($patientBytes, $recordBytes));
    }

    public function asked(string $personId, SafetyFacts $facts): FactsAsked
    {
        $person = Person::query()->findOrFail($personId, ['id', 'birth_date', 'sex']);

        return FactsAsked::for($person->birth_date === null ? null : $this->births->age($person->birth_date), $facts->ageYears, $person->sex, $this->settings);
    }
}
