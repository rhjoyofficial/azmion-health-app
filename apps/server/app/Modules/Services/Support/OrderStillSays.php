<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Services\Models\ServiceOrder;
use Carbon\CarbonImmutable;

/** Is an SMS about an order still true when it leaves (plan-WP-15 decision 13)? What has ended stays so; "it waits for you" is over with the answer. */
final class OrderStillSays implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $status = ServiceOrder::query()->whereKey($id)->value('status');

        return match ($templateKey) {
            OrderNotices::WAITING => $status === 'requested',
            OrderNotices::ENDED => in_array($status, ['cancelled', 'rejected'], true),
            default => $status !== null,
        };
    }
}
