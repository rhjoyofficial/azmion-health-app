<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Partner;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Models\User;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\PartnerSide;
use App\Modules\Services\Support\ServiceProblem;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * What every tap of a partner has in common: the order is held, then the login is asked again under that lock, and the order must still
 * stand where the page showed it. If a colleague or the patient was faster, nothing is written, and the answer says how it stands now.
 */
final class PartnerMove
{
    public function __construct(private readonly PartnerSide $side, private readonly OrderMoves $moves, private readonly StillSignedIn $signedIn) {}

    /**
     * @param  list<string>  $from  the states in which this tap means something
     * @param  Closure(ServiceOrder): void  $do
     *
     * @throws ServiceProblem changed_meanwhile (409)
     */
    public function handle(User $user, string $orderId, array $from, Closure $do): ServiceOrder
    {
        return DB::transaction(function () use ($user, $orderId, $from, $do): ServiceOrder {
            $this->side->open($user, $orderId);
            $this->moves->hold($orderId);
            $this->signedIn->assert($user->id);
            $order = $this->side->open($user, $orderId);
            if (! in_array($order->status, $from, true)) {
                throw new ServiceProblem('changed_meanwhile', facts: ['order_status' => $order->status]);
            }
            $do($order);

            return $order->refresh();
        }, 3);
    }
}
