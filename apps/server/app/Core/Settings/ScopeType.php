<?php

declare(strict_types=1);

namespace App\Core\Settings;

/** Where a setting value may live (`settings.scope_type`, spec/08 section 0 "Scope"). */
enum ScopeType: string
{
    case Global = 'global';
    case Speciality = 'speciality';
    case Doctor = 'doctor';
    case Area = 'area';
    case Role = 'role';
}
