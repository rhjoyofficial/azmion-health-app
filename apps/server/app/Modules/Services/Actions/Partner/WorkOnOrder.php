<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Partner;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\ServiceProblem;

/**
 * The steps of a partner after its yes. A lab: who comes, the sample is taken, done. A pharmacy: packed, on the way, done. The patient sees
 * each of them. Medicines are neither packed nor sent on a prescription that does not count any more (plan-WP-22 decision 6).
 */
final class WorkOnOrder
{
    public function __construct(private readonly PartnerMove $move, private readonly OrderMoves $moves, private readonly PharmacyPapers $papers, private readonly Clock $clock) {}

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

    public function packed(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['accepted'], function (ServiceOrder $order) use ($user): void {
            $this->assertMedicine($order);
            $this->moves->change($order, 'packed', ['status' => 'in_progress', 'step' => 'packed'], by: $user->id);
        });
    }

    public function onTheWay(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['in_progress'], function (ServiceOrder $order) use ($user): void {
            $this->assertMedicine($order);
            if ($order->step !== 'packed') {
                throw new ServiceProblem('changed_meanwhile', facts: ['order_status' => $order->status]);
            }
            $this->moves->change($order, 'on_the_way', ['step' => 'on_the_way'], by: $user->id);
        });
    }

    /** With the end the phone and the address go from the page of the partner. */
    public function complete(User $user, string $orderId): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['in_progress'],
            function (ServiceOrder $order) use ($user): void {
                if ($order->kind === OrderAccess::MEDICINE && $order->step !== 'on_the_way') {
                    throw new ServiceProblem('not_on_the_way');
                }
                $this->moves->change($order, 'completed', ['status' => 'completed', 'contact_hidden_at' => $this->clock->now()], by: $user->id);
            });
    }

    /** @throws ServiceProblem no_parcel, paper_stopped (409) */
    private function assertMedicine(ServiceOrder $order): void
    {
        if ($order->kind !== OrderAccess::MEDICINE || $order->prescription_version_id === null) {
            throw new ServiceProblem('no_parcel');
        }
        if (! $this->papers->isValid($order->prescription_version_id)) {
            throw new ServiceProblem('paper_stopped');
        }
    }
}
