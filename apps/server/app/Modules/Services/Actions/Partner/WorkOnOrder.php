<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Partner;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\ServiceProblem;

/** The steps of a lab after its yes: who comes, the sample is taken, done. The patient sees each of them. */
final class WorkOnOrder
{
    public function __construct(private readonly PartnerMove $move, private readonly OrderMoves $moves, private readonly Clock $clock) {}

    /** Who comes to the house. It can be said again while nobody has begun: then somebody else comes. */
    public function send(User $user, string $orderId, string $name, ?string $phone): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['accepted', 'scheduled'], function (ServiceOrder $order) use ($user, $name, $phone): void {
            if ($order->kind !== LabOrder::HOME) {
                throw new ServiceProblem('no_visit');
            }
            $this->moves->change($order, 'visitor_named', ['status' => 'scheduled', 'scheduled_for' => $order->scheduled_for ?? $order->wanted_from ?? $this->clock->now(),
                'visitor_name_enc' => $name, 'visitor_phone_enc' => $phone], 'visitor_named', $user->id);
        });
    }

    public function sampleTaken(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['accepted', 'scheduled'], function (ServiceOrder $order) use ($user): void {
            if (! in_array($order->kind, [LabOrder::HOME, LabOrder::WALK_IN], true)) {
                throw new ServiceProblem('no_sample');
            }
            $this->moves->change($order, 'sample_taken', ['status' => 'in_progress', 'step' => 'sample_taken'], by: $user->id);
        });
    }

    /** With the end the phone and the address go from the page of the partner. */
    public function complete(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['in_progress'],
            fn (ServiceOrder $order) => $this->moves->change($order, 'completed', ['status' => 'completed', 'contact_hidden_at' => $this->clock->now()], by: $user->id));
    }
}
