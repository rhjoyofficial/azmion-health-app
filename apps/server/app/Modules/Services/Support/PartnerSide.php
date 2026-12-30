<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Models\User;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The only way a partner reads orders (plan-WP-22 decision 10): the living row of this login in `partner_users`, then its own orders
 * that were sent to it. An order nobody paid was never sent, so it does not exist here. Every no is the 404 of an id that is not there.
 * It is asked anew at every call: a login that was taken off the partner sees nothing on its next request.
 */
final class PartnerSide
{
    public function partnerOf(User $user): Partner
    {
        $partnerId = PartnerUser::query()->where('user_id', $user->id)->whereNull('revoked_at')->value('partner_id');

        return ($partnerId === null ? null : Partner::query()->find($partnerId)) ?? throw new NotFoundHttpException;
    }

    /** @return Builder<ServiceOrder> */
    public function orders(User $user): Builder
    {
        return ServiceOrder::query()->where('partner_id', $this->partnerOf($user)->id)->whereNotNull('sent_at');
    }

    public function open(User $user, string $orderId): ServiceOrder
    {
        return (Str::isUuid($orderId) ? $this->orders($user)->whereKey($orderId)->first() : null) ?? throw new NotFoundHttpException;
    }
}
