<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Support\Facades\DB;

/**
 * The one checker (plan-WP-17 decision 9). It writes nothing. It runs when a draft is saved, in the preview and again inside the
 * signing; only the last one counts.
 */
final class CheckPrescription
{
    public function __construct(
        private readonly CaseReader $reader,
        private readonly NeverRemoteCheck $never,
        private readonly RuleCheck $rules,
        private readonly AllergyCheck $allergies,
        private readonly PairCheck $pairs,
        private readonly AmountCheck $amounts,
        private readonly WordsCheck $words,
        private readonly RuleSetService $sets,
    ) {}

    public function check(PrescriptionVersion $version, Prescription $prescription, ConsultState $consult): CheckResult
    {
        $set = $this->sets->active(RuleSetKind::MedicineRules);
        $case = $this->reader->read($version, $prescription, $consult, $set->id);
        $findings = [
            ...$this->never->findings($case),
            ...$this->words->findings($version),
            ...$this->rules->findings($case),
            ...$this->allergies->findings($case),
            ...$this->pairs->findings($case),
            ...$this->amounts->findings($case),
        ];
        // The loudest first; inside a level as they were found, so the same draft gives the same list.
        $loud = [Level::Stop->value => 0, Level::Serious->value => 1, Level::Tick->value => 2, Level::Quiet->value => 3];
        usort($findings, static fn (Finding $a, Finding $b): int => $loud[$a->level->value] <=> $loud[$b->level->value]);

        return new CheckResult($findings, $set->id, $set->versionNo, $set->sampleMode,
            DB::table('medicine_interactions')->whereNull('ended_by')->count(),
            DB::table('ingredients')->where('never_remote', false)->count(),
            DB::table('medicine_rules')->where('rule_set_id', $set->id)->whereNotNull('generic_name')->whereRaw("jsonb_exists(applies_when, 'pregnancy')")
                ->distinct()->count('generic_name'));
    }
}
