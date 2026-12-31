<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Models\MedicineRule;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\AllergyWords;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\Patient;
use App\Modules\Prescriptions\Support\RunningMedicines;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/** Reads once what the checks look at. Nothing here writes, and nothing here knows of a hidden medicine. */
final class CaseReader
{
    public function __construct(
        private readonly CallFacts $calls,
        private readonly RunningMedicines $running,
        private readonly AllergyWords $allergies,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function read(PrescriptionVersion $version, Prescription $prescription, ConsultState $consult, string $ruleSetId): CheckedCase
    {
        $version->load(['items' => fn (Relation $items) => $items->orderBy('sort'), 'items.ingredients', 'items.medicine', 'tests']);

        return $this->ofLines(array_values($version->items->map(self::line(...))->all()), $consult, SafetyFacts::fromJson($version->safety_facts_enc), $ruleSetId, $prescription->id, $version->follow_up_after_days);
    }

    /**
     * Lines that stand in no draft yet can be looked at too (CheckHeard).
     *
     * @param  list<CheckedLine>  $lines
     * @param  string|null  $prescriptionId  the prescription of this consult, which is not compared with itself
     */
    public function ofLines(array $lines, ConsultState $consult, SafetyFacts $facts, string $ruleSetId, ?string $prescriptionId, ?int $visitAfterDays = null): CheckedCase
    {
        $today = DhakaTime::date($this->clock->now());
        $person = Patient::get($consult->personId);
        $contents = [];
        foreach ($lines as $line) {
            foreach ($line->contents as $content) {
                $contents[$content->id] = $content->name;
            }
        }
        $doctor = (string) DoctorRows::loginOf((string) $consult->doctorId);
        $ask = [];
        foreach ($this->settings->json('rx.ask_above_units') as $unit => $most) {
            if (is_int($most)) {
                $ask[(string) $unit] = $most;
            }
        }

        return new CheckedCase(
            lines: $lines,
            mode: $consult->mode,
            label: $consult->label,
            videoSeconds: $this->calls->videoSeconds($consult->id),
            videoSecondsNeeded: $this->settings->int('rx.list_a_min_video_seconds'),
            today: $today,
            ageYears: self::age($person, $today) ?? $facts->ageYears,
            facts: $facts,
            rules: $this->rules($ruleSetId, array_values($contents), array_values(array_filter(array_column($lines, 'medicineId')))),
            pairs: $this->pairs(array_values($contents)),
            allergies: $this->allergiesOf($person->id, $facts),
            running: $this->running->visibleTo($doctor, $person->id, $prescriptionId, $today),
            priorDays: $this->running->priorDays($doctor, $person->id, $prescriptionId, array_map(strval(...), array_keys($contents))),
            askAbove: $ask,
            isPractice: $this->settings->bool('system.sample_mode'),
            visitAfterDays: $visitAfterDays,
        );
    }

    /** Whole years on this day in Dhaka; null: the profile has no birth date. */
    public static function age(Patient $person, string $today): ?int
    {
        return $person->birthDate === null ? null : (int) CarbonImmutable::parse($person->birthDate->toDateString(), 'UTC')->diffInYears(CarbonImmutable::parse($today, 'UTC'), true);
    }

    /**
     * The living pairs that touch one of these contents. Also for a hidden medicine: it is asked with the contents of the new lines.
     *
     * @param  list<string>  $names
     * @return list<PairRow>
     */
    public function pairs(array $names): array
    {
        if ($names === []) {
            return [];
        }

        return array_values(MedicineInteraction::query()->whereNull('ended_by')->where(fn (Builder $q) => $q->whereIn('generic_a', $names)->orWhereIn('generic_b', $names))
            ->orderBy('generic_a')->orderBy('generic_b')->get()
            ->map(static fn (MedicineInteraction $pair): PairRow => new PairRow($pair->id, $pair->generic_a, $pair->generic_b, match ($pair->severity) {
                'minor', 'moderate' => $pair->severity,
                default => 'major',
            }, $pair->text_en, null))->all());
    }

    private static function line(PrescriptionItem $item): CheckedLine
    {
        return new CheckedLine(
            $item->id,
            $item->name_snapshot,
            array_values($item->ingredients->sortBy('name')->map(static fn (Ingredient $one): Content => new Content($one->id, $one->name, $one->never_remote))->all()),
            DoseLine::of($item),
            $item->medicine_id,
            $item->continues_item_id,
            $item->medicine === null || $item->medicine->is_active,
            $item->prior_evidence_confirmed && $item->prior_evidence_vault_item_id !== null,
        );
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $medicineIds
     * @return list<RuleRow>
     */
    private function rules(string $ruleSetId, array $names, array $medicineIds): array
    {
        return array_values(MedicineRule::query()->where('rule_set_id', $ruleSetId)
            ->where(fn (Builder $q) => $q->whereIn('generic_name', $names)->orWhereIn('medicine_id', $medicineIds))->orderBy('id')->get()
            ->map(static fn (MedicineRule $rule): RuleRow => new RuleRow($rule->id, $rule->generic_name, $rule->medicine_id, $rule->list_tag,
                $rule->applies_when, $rule->on_violation, $rule->reason_en, $rule->reason_bn))->all());
    }

    /** @return list<AllergyRow> */
    private function allergiesOf(string $personId, SafetyFacts $facts): array
    {
        $said = [];
        foreach (DB::table('person_allergies')->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get(['substance', 'substance_generic']) as $allergy) {
            $said[] = [trim($allergy->substance.($allergy->substance_generic === null ? '' : " ({$allergy->substance_generic})")), false];
        }
        foreach ($facts->allergyWords as $words) {
            $said[] = [$words, true];
        }
        $known = $this->allergies->contentsOf(array_values(array_unique(array_column($said, 0))));

        return array_map(static fn (array $one): AllergyRow => new AllergyRow($one[0], $known[$one[0]] ?? null, $one[1]), $said);
    }
}
