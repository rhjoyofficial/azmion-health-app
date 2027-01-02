<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Modules\Prescriptions\Support\DosePlan;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;

/** The patient's part as a page shows it (RxPreview.words): the preview of the doctor and the reading of the office. */
final class WordsJson
{
    /** @return array<string, mixed> */
    public static function of(PatientWords $words): array
    {
        return [
            'number' => $words->number, 'version' => $words->version, 'date' => $words->date, 'label' => $words->label,
            'patient' => ['name' => $words->patientName, 'age' => $words->age, 'sex' => $words->sex, 'weightKg' => $words->weightKg],
            'doctor' => ['nameBn' => $words->doctorNameBn, 'nameEn' => $words->doctorNameEn, 'degrees' => $words->doctorDegrees, 'bmdcNumber' => $words->bmdcNumber],
            'diagnosis' => $words->diagnosis,
            'lines' => array_map(self::line(...), $words->lines),
            'tests' => $words->tests, 'adviceBn' => $words->adviceBn, 'adviceEn' => $words->adviceEn, 'followUpOn' => $words->followUpOn,
        ];
    }

    /** @return array<string, mixed> RxWordsLine */
    private static function line(WordsLine $line): array
    {
        return [
            'name' => $line->name, 'contents' => $line->contents, 'strength' => $line->strength, 'route' => $line->route, 'typed' => $line->typedByDoctor,
            'continues' => $line->continues, 'pictures' => (new DosePlan)->pictures($line->dose), 'sentenceBn' => $line->sentenceBn, 'sentenceEn' => $line->sentenceEn,
            'ownWords' => $line->ownWords,
        ];
    }
}
