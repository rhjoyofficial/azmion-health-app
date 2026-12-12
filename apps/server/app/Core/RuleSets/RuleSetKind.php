<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

/** The five kinds of versioned rule data (spec/08 section 3.1, spec/02 rule_sets.kind). */
enum RuleSetKind: string
{
    case MedicineRules = 'medicine_rules';
    case DangerSigns = 'danger_signs';
    case CriticalValues = 'critical_values';
    case Helplines = 'helplines';
    case Hospitals = 'hospitals';
}
