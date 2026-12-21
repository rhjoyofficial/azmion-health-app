<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\DisplayNamesForKind;

/** The work names of partner accounts, from staff_profiles (plan-WP-09 decision 49), in one query per page. */
final class PartnerDisplayNames implements DisplayNamesForKind
{
    use ReadsProfileNames;

    public function kind(): string
    {
        return 'partner';
    }
}
