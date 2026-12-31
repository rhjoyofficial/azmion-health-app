<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who of the patient's side may do what with an order at a partner (plan-WP-22 decision 3): the person, a manager of the family for a
 * dependant, a caregiver with the scope `bookings`; a medicine order shows a prescription, so there `prescriptions` as well. Whoever
 * only had something shared with them has no part in it. Every no is the 404 of an id that does not exist.
 */
final class OrderAccess
{
    public const string MEDICINE = 'medicine';

    public function __construct(private readonly PersonGuard $guard) {}

    /** May this login order for the person, and see what was ordered? */
    public function side(User $viewer, string $personId, bool $isMedicine = false): PersonBasis
    {
        $basis = $this->ask($viewer, $personId, Scope::Bookings);

        return $isMedicine ? $this->ask($viewer, $personId, Scope::Prescriptions) : $basis;
    }

    public function open(User $viewer, string $orderId): ServiceOrder
    {
        $order = (Str::isUuid($orderId) ? ServiceOrder::query()->find($orderId) : null) ?? throw new NotFoundHttpException;
        $this->side($viewer, $order->person_id, $order->kind === self::MEDICINE);

        return $order;
    }

    /** The same for a payment: a caregiver needs the scope `payments` as well. */
    public function openAsPayer(User $viewer, string $orderId): ServiceOrder
    {
        $order = $this->open($viewer, $orderId);
        $this->ask($viewer, $order->person_id, Scope::Payments);

        return $order;
    }

    private function ask(User $viewer, string $personId, Scope $scope): PersonBasis
    {
        $basis = $this->guard->authorize($viewer, $personId, $scope);

        return $basis === PersonBasis::Shared ? throw new NotFoundHttpException : $basis;
    }
}
