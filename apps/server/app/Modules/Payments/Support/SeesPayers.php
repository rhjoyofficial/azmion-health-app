<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Reports\Sight;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;

/**
 * Who of those that may read the money also reads whose it is (spec/03 RL-12: the approver sees sums, never people). A role that gets the
 * right to read the money later sees nobody until it is named here.
 */
final readonly class SeesPayers
{
    private const array WORK_WITH_PAYERS = ['OPS', 'FIN', 'ADM'];

    public function __construct(private PermissionSet $permissions) {}

    public function of(User $viewer): bool
    {
        return Sight::of($this->permissions->rolesFor($viewer), self::WORK_WITH_PAYERS, ['APR']) === Sight::Rows;
    }
}
