<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The patient's side leaves an order (plan-WP-22 decision 23, default 2). Up to the border of the setting `services.free_cancel_until` all
 * of the money goes back by itself; after it nothing is cancelled here, and the office decides. A second tap changes nothing.
 */
final class CancelOrder
{
    /** Up to the partner's yes, or up to the moment it sets out or begins. */
    private const array FREE = ['partner_yes' => ['requested'], 'partner_started' => ['requested', 'accepted', 'scheduled']];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PersonAccess $people,
        private readonly OrderAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly OrderMoves $moves,
        private readonly EndOrder $end,
        private readonly SettingsService $settings,
    ) {}

    /** @throws ServiceProblem too_late_to_cancel, over (409) */
    public function handle(User $user, string $orderId): ServiceOrder
    {
        return DB::transaction(function () use ($user, $orderId): ServiceOrder {
            $this->guard->hold($this->access->open($user, $orderId)->person_id);
            $this->signedIn->assert($user->id);
            $order = $this->moves->hold($orderId) ?? throw new NotFoundHttpException;
            // Asked again under the locks: a right that ended a moment ago cancels nothing.
            $this->people->forget();
            $this->access->open($user, $orderId);
            if ($order->status === 'cancelled') {
                return $order;
            }
            if (! $this->isFree($order)) {
                throw new ServiceProblem(in_array($order->status, ['completed', 'rejected'], true) ? 'over' : 'too_late_to_cancel');
            }
            $this->end->handle($order, 'cancelled', 'order_cancelled', 'cancelled_by_patient', $user->id);

            return $order->refresh();
        }, 3);
    }

    /** May the patient's side still leave it by itself? */
    public function isFree(ServiceOrder $order): bool
    {
        return in_array($order->status, self::FREE[$this->settings->enum('services.free_cancel_until')], true);
    }
}
