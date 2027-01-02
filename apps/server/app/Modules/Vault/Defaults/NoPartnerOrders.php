<?php

declare(strict_types=1);

namespace App\Modules\Vault\Defaults;

use App\Models\User;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ReportOrder;
use Carbon\CarbonImmutable;

/** Without the module of the orders there are no orders: every answer is no. */
final class NoPartnerOrders implements PartnerOrderRight
{
    public function mayAdd(User $user, string $orderId): ?ReportOrder
    {
        return null;
    }

    public function toAdd(User $user, string $orderId): ?ReportOrder
    {
        return null;
    }

    public function toShow(User $user, string $orderId): ?ReportOrder
    {
        return null;
    }

    public function toWithdraw(User $user, string $orderId, CarbonImmutable $keptAt): ?bool
    {
        return null;
    }

    public function note(string $orderId, string $word, User $by): void {}

    public function partnerNames(array $orderIds): array
    {
        return [];
    }
}
