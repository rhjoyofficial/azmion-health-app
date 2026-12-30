<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

/**
 * Which field stands where in the signed words of format 1 (plan-WP-17 decision 20). Nothing here changes once a prescription is
 * signed: a new field makes format 2.
 *
 * @phpstan-type Dose1 array{kind: string, unit: string, morning: string|null, noon: string|null, night: string|null, amount: string|null, max_per_day: string|null, every_hours: string|null, step_days: string|null, week_days: list<string>|null, month_day: string|null, food: string|null, food_minutes: string|null, days: string|null, until_next_visit: bool, times: string|null}
 * @phpstan-type Fields1 array{number: string, version: string, date: string, label: string, patient: array{name: string, age: string, sex: string, weight_kg: string|null}, doctor: array{name_bn: string, name_en: string, degrees: string, bmdc_number: string}, diagnosis: string, lines: list<array{name: string, contents: list<array{name: string, strength: string|null}>, strength: string|null, route: string, typed_by_doctor: bool, continues: bool, dose: Dose1, sentence_bn: string, sentence_en: string, own_words: string|null}>, tests: list<array{name: string, note: string|null}>, advice_bn: string|null, advice_en: string|null, follow_up_on: string|null}
 */
final class WriteFormat1
{
    /** @return array<string, mixed> */
    public static function patient(PatientWords $words): array
    {
        return [
            'part' => 'patient',
            'number' => $words->number,
            'version' => $words->version,
            'date' => $words->date,
            'label' => $words->label,
            'patient' => ['name' => $words->patientName, 'age' => $words->age, 'sex' => $words->sex, 'weight_kg' => $words->weightKg],
            'doctor' => [
                'name_bn' => $words->doctorNameBn, 'name_en' => $words->doctorNameEn, 'degrees' => $words->doctorDegrees,
                'bmdc_number' => $words->bmdcNumber,
            ],
            'diagnosis' => $words->diagnosis,
            'lines' => array_map(static fn (WordsLine $line): array => [
                'name' => $line->name,
                'contents' => array_map(static fn (array $content): array => ['name' => $content['name'], 'strength' => $content['strength']], $line->contents),
                'strength' => $line->strength,
                'route' => $line->route,
                'typed_by_doctor' => $line->typedByDoctor,
                'continues' => $line->continues,
                'dose' => $line->dose->fields(),
                'sentence_bn' => $line->sentenceBn,
                'sentence_en' => $line->sentenceEn,
                'own_words' => $line->ownWords,
            ], $words->lines),
            'tests' => array_map(static fn (array $test): array => ['name' => $test['name'], 'note' => $test['note']], $words->tests),
            'advice_bn' => $words->adviceBn,
            'advice_en' => $words->adviceEn,
            'follow_up_on' => $words->followUpOn,
        ];
    }

    /** @return array<string, mixed> */
    public static function record(RecordWords $words): array
    {
        return [
            'part' => 'record',
            'number' => $words->number,
            'version' => $words->version,
            'facts' => $words->facts,
            'answers' => $words->answers,
            'warnings' => array_map(static fn (array $warning): array => [
                'code' => $warning['code'], 'kind' => $warning['kind'], 'severity' => $warning['severity'], 'line' => $warning['line'],
                'text' => $warning['text'], 'reason' => $warning['reason'],
            ], $words->warnings),
            'checked_against' => [
                'rule_set' => $words->checkedAgainst['rule_set'], 'medicine_list' => $words->checkedAgainst['medicine_list'],
                'pairs' => $words->checkedAgainst['pairs'],
            ],
        ];
    }
}
