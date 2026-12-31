<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Partner;

use App\Models\User;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\OrderNotices;
use App\Modules\Services\Support\ServiceProblem;

/** Yes or no of the partner to an order that is paid (plan-WP-22 decision 2). A no gives all of the money back. */
final class AnswerOrder
{
    /** Why not, for the patient and for us; fixed words, so nobody writes something about a person here. */
    public const array REASONS = ['no_time', 'too_far', 'cannot_do', 'other'];

    public function __construct(private readonly PartnerMove $move, private readonly OrderMoves $moves, private readonly EndOrder $end, private readonly OrderNotices $notices) {}

    public function accept(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['requested'], function (ServiceOrder $order) use ($user): void {
            // A pharmacy says yes with its price, and the payment makes the order accepted (decision 3).
            if ($order->kind === OrderAccess::MEDICINE) {
                throw new ServiceProblem('price_first');
            }
            $this->moves->change($order, 'accepted', ['status' => 'accepted'], by: $user->id);
            $this->notices->patient($order, OrderNotices::ACCEPTED);
        });
    }

    /** @param value-of<self::REASONS> $reason */
    public function decline(User $user, string $orderId, string $reason): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['requested'],
            fn (ServiceOrder $order) => $this->end->handle($order, 'rejected', 'partner_declined', "declined_{$reason}", $user->id));
    }
}
