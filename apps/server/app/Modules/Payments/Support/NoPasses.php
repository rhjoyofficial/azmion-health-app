<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Contracts\PassDeals;
use LogicException;

/** Until WP-19 is there, no consult goes to another doctor. */
final class NoPasses implements PassDeals
{
    public function find(string $interventionId): ?PassDeal
    {
        return null;
    }

    public function mayDecide(User $user, string $interventionId): bool
    {
        return false;
    }

    public function lock(string $interventionId, ?User $payer = null): void {}

    public function accept(string $interventionId): bool
    {
        return false;
    }

    public function settled(string $interventionId, string $how, ?string $checkoutId = null, ?string $dueId = null, ?string $refundId = null): void
    {
        throw new LogicException("there is no pass {$interventionId}");
    }
}
