<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

use App\Modules\Prescriptions\Support\DoseLine;

/**
 * Reads the signed words of format 1. NEVER deleted and never changed: papers of this format live for years (plan-WP-17 decision 20).
 * New words become format 2 with a reader of their own.
 *
 * @phpstan-import-type Fields1 from WriteFormat1
 */
final class ReadFormat1
{
    /** @param  array<string, mixed>  $words */
    public static function patient(array $words): PatientWords
    {
        /** @var Fields1 $words the seal says that WriteFormat1 wrote them */
        return new PatientWords(
            number: $words['number'],
            version: (int) $words['version'],
            date: $words['date'],
            label: $words['label'],
            patientName: $words['patient']['name'],
            age: $words['patient']['age'],
            sex: $words['patient']['sex'],
            weightKg: $words['patient']['weight_kg'],
            doctorNameBn: $words['doctor']['name_bn'],
            doctorNameEn: $words['doctor']['name_en'],
            doctorDegrees: $words['doctor']['degrees'],
            bmdcNumber: $words['doctor']['bmdc_number'],
            diagnosis: $words['diagnosis'],
            lines: array_map(self::line(...), $words['lines']),
            tests: $words['tests'],
            adviceBn: $words['advice_bn'],
            adviceEn: $words['advice_en'],
            followUpOn: $words['follow_up_on'],
        );
    }

    /** @param  array<string, mixed>  $words */
    public static function record(array $words): RecordWords
    {
        /** @var array{number: string, version: string, facts: array<string, mixed>, answers: array<string, mixed>, warnings: list<array{code: string, kind: string, severity: string, line: string|null, text: string, reason: string|null}>, checked_against: array{rule_set: string, medicine_list: string, pairs: string}} $words */
        return new RecordWords(
            number: $words['number'],
            version: (int) $words['version'],
            facts: $words['facts'],
            answers: $words['answers'],
            warnings: array_map(static fn (array $warning): array => [...$warning, 'line' => $warning['line'] === null ? null : (int) $warning['line']], $words['warnings']),
            checkedAgainst: [...$words['checked_against'], 'pairs' => (int) $words['checked_against']['pairs']],
        );
    }

    /** @param  Fields1['lines'][number]  $line */
    private static function line(array $line): WordsLine
    {
        $number = static fn (?string $text): ?int => $text === null ? null : (int) $text;
        $dose = $line['dose'];

        return new WordsLine(
            name: $line['name'],
            contents: $line['contents'],
            strength: $line['strength'],
            route: $line['route'],
            typedByDoctor: $line['typed_by_doctor'],
            continues: $line['continues'],
            dose: DoseLine::fromFields([
                'kind' => $dose['kind'], 'unit' => $dose['unit'],
                'morning' => $dose['morning'], 'noon' => $dose['noon'], 'night' => $dose['night'],
                'amount' => $dose['amount'], 'max_per_day' => $dose['max_per_day'], 'every_hours' => $number($dose['every_hours']),
                'step_days' => $number($dose['step_days']),
                'week_days' => $dose['week_days'] === null ? null : array_map(intval(...), $dose['week_days']),
                'month_day' => $number($dose['month_day']), 'food' => $dose['food'], 'food_minutes' => $number($dose['food_minutes']),
                'days' => $number($dose['days']), 'until_next_visit' => $dose['until_next_visit'], 'times' => $number($dose['times']),
            ]),
            sentenceBn: $line['sentence_bn'],
            sentenceEn: $line['sentence_en'],
            ownWords: $line['own_words'],
        );
    }
}
