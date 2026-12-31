<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Services\Models\ServiceOrder;

/** Orders that a partner has not answered in time, and patients the office has to phone about an order. */
final readonly class OrdersDesk implements DeskWork
{
    public function __construct(private DeskCount $count, private AnswerTime $answer) {}

    public function linesFor(User $staff): array
    {
        return OfficeOfOrders::holds($staff) ? [
            // Every one of them is late already.
            'orders_late' => fn (): ?DeskLine => $this->count->since($this->answer->late(), 'sent_at', '/admin/service-orders?filter[state]=late', 0),
            'orders_to_call' => fn (): ?DeskLine => $this->count->due(ServiceOrder::query()->whereNotNull('call_due_at'), 'call_due_at', '/admin/service-orders?filter[state]=call'),
        ] : [];
    }
}
