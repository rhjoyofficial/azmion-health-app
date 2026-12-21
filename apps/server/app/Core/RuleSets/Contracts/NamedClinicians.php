<?php

declare(strict_types=1);

namespace App\Core\RuleSets\Contracts;

/**
 * Who is a named medical lead, for publishing rule data outside sample mode (plan-WP-09 decision 15, spec/03 M11
 * note, RT-14). Core never reads `app/Modules`, so RuleSetService asks through this contract. The default answer is
 * "nobody" (`Defaults\NoNamedClinicians`, fail closed): with it, nothing is published outside sample mode.
 * Foundation binds the real reader (`Support\NamedMedicalLeads`): an active ML grant AND a BMDC number on the staff
 * profile that does not start with `SAMPLE-` (decision 35, review R18).
 */
interface NamedClinicians
{
    public function isNamedMedicalLead(string $userId): bool;
}
