<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Is this one of our people who look after the partners and their orders? Finance holds `services.orders.track` too, and sees only the money. */
final class OfficeOfOrders
{
    public static function holds(User $user): bool
    {
        return $user->account_kind === 'staff' && Gate::forUser($user)->allows(ServicePermissions::PARTNERS) && Gate::forUser($user)->allows(ServicePermissions::TRACK);
    }
}
