<?php

declare(strict_types=1);

namespace App\Core\RuleSets\Defaults;

use App\Core\RuleSets\Contracts\NamedClinicians;

/** Fail closed (plan-WP-09 decision 15): nobody is a named medical lead until Foundation binds the real reader. */
final class NoNamedClinicians implements NamedClinicians
{
    public function isNamedMedicalLead(string $userId): bool
    {
        return false;
    }
}
