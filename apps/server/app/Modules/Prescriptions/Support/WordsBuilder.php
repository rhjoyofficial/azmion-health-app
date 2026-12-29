<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\Person;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionTest;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\RecordWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds the two parts that are signed out of a checked draft (plan-WP-17 decision 20). The preview and the signature both come here, so
 * what is signed is what was seen, or the hash differs.
 */
final class WordsBuilder
{
    public function __construct(private readonly DosePlan $plan, private readonly Clock $clock) {}

    public function patient(Prescription $prescription, PrescriptionVersion $version, Consult $consult): PatientWords
    {
        $today = DhakaTime::date($this->clock->now());
        $person = Person::query()->findOrFail($prescription->person_id);
        $doctor = DB::table('doctors')->where('id', $prescription->doctor_id)->first(['title', 'full_name', 'bmdc_number']);
        $facts = SafetyFacts::fromJson($version->safety_facts_enc);
        $name = trim(trim((string) $doctor?->title).' '.$doctor?->full_name);

        return new PatientWords(
            number: $prescription->number,
            version: $version->version_no,
            date: $today,
            label: $consult->label === 'first' ? 'first_visit' : 'follow_up',
            patientName: $person->display_name,
            age: self::ageWords($person->birth_date?->toDateString(), $today, $facts->ageYears),
            sex: $person->sex,
            weightKg: $facts->weightKg,
            doctorNameBn: $name,
            doctorNameEn: $name,
            doctorDegrees: DB::table('doctor_qualifications')->where('doctor_id', $prescription->doctor_id)->orderBy('sort')->orderBy('id')->pluck('degree')->implode(', '),
            bmdcNumber: (string) $doctor?->bmdc_number,
            diagnosis: trim((string) $version->diagnosis_enc),
            lines: array_values($version->items->map($this->line(...))->all()),
            tests: array_values($version->tests->sortBy('sort')->map(static fn (PrescriptionTest $test): array => ['name' => $test->test_name, 'note' => $test->note])->all()),
            adviceBn: $version->advice_bn,
            adviceEn: $version->advice_en,
            followUpOn: $version->follow_up_after_days === null ? null : CarbonImmutable::parse($today, 'UTC')->addDays($version->follow_up_after_days)->toDateString(),
        );
    }

    /** @param  array<string, string|null>  $answers  by Finding::key() */
    public function record(Prescription $prescription, PrescriptionVersion $version, CheckResult $result, array $answers): RecordWords
    {
        $lineOf = array_flip($version->items->pluck('id')->values()->all());
        $person = Person::query()->findOrFail($prescription->person_id);
        $said = [];
        $warnings = [];
        foreach ($result->findings as $finding) {
            $severity = $finding->level->severity();
            if ($severity === null) {
                continue;
            }
            $answer = $answers[$finding->key()] ?? null;
            $line = $finding->itemId === null ? null : $lineOf[$finding->itemId] + 1;
            if ($finding->asks !== null && $finding->level->needsAnswer()) {
                $said[$finding->code.'|'.($line ?? '')] = $finding->asks === 'in_person' ? "seen in person: {$answer}" : 'I do not prescribe it here';
            }
            $warnings[] = ['code' => $finding->code, 'kind' => $finding->kind, 'severity' => $severity, 'line' => $line, 'text' => $finding->textEn,
                'reason' => $finding->level === Level::Serious ? $answer : null];
        }

        return new RecordWords(
            number: $prescription->number,
            version: $version->version_no,
            facts: [...SafetyFacts::fromJson($version->safety_facts_enc)->toArray(), 'birth_date_known' => $person->birth_date !== null],
            answers: $said,
            warnings: $warnings,
            checkedAgainst: ['rule_set' => (string) $result->ruleSetNo, 'medicine_list' => self::listName(), 'pairs' => $result->pairsKnown],
        );
    }

    private function line(PrescriptionItem $item): WordsLine
    {
        $dose = DoseLine::of($item);
        $strengths = $item->medicine_id === null ? [] : DB::table('medicine_ingredients')->where('medicine_id', $item->medicine_id)->pluck('strength', 'ingredient_id')->all();
        $contents = $item->ingredients->sortBy('name')->map(static fn (Ingredient $one): array => ['name' => $one->name, 'strength' => $strengths[$one->id] ?? null])->values()->all();
        $continues = $item->continues_item_id !== null;

        return new WordsLine($item->name_snapshot, array_values($contents), $item->strength, $item->route, $item->medicine_id === null, $continues, $dose,
            $this->plan->sentence($dose, 'bn', continues: $continues), $this->plan->sentence($dose, 'en', continues: $continues), $item->instructions_bn);
    }

    /** "34 years"; a child under two in months, a baby under one month in days. */
    private static function ageWords(?string $birth, string $today, ?int $told): string
    {
        if ($birth === null) {
            return $told === null ? '' : ($told === 1 ? '1 year' : "{$told} years");
        }
        $from = CarbonImmutable::parse($birth, 'UTC');
        $to = CarbonImmutable::parse($today, 'UTC');
        $months = (int) $from->diffInMonths($to, true);
        [$n, $unit] = match (true) {
            $months < 1 => [(int) $from->diffInDays($to, true), 'day'],
            $months < 24 => [$months, 'month'],
            default => [(int) $from->diffInYears($to, true), 'year'],
        };

        return "{$n} {$unit}".($n === 1 ? '' : 's');
    }

    private static function listName(): string
    {
        // At most one is active (medicine_import_batches_one_active_unique).
        $batch = DB::table('medicine_import_batches')->where('status', 'active')->value('id');

        return is_string($batch) ? $batch : 'none';
    }
}
