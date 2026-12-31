<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Models\User;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\ServicePermissions;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The office stops an open order (plan-WP-22 decisions 13 and 23), also one that the partner has begun: a spoiled sample, a partner that
 * does not come. All of the money goes back. Only when the patient asks after the partner has begun, nothing goes back, as when
 * the patient cancels. Nobody stops an order of the own side: the money would come to them.
 */
final class StopOrder
{
    public const string PATIENT_ASKED = 'patient_asked';

    /** Fixed words, so nobody writes something about a person here. */
    public const array REASONS = [self::PATIENT_ASKED, 'partner_failed', 'sample_spoiled', 'other'];

    private const int ALL_BP = 10000;

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly OrderMoves $moves,
        private readonly StillSignedIn $signedIn,
        private readonly TwoPeople $people,
        private readonly CancelOrder $cancel,
        private readonly EndOrder $end,
    ) {}

    /**
     * @param  value-of<self::REASONS>  $reason
     *
     * @throws ServiceProblem over, own_order (409)
     */
    public function handle(User $by, string $orderId, string $reason): void
    {
        $this->guard->check($by, ServicePermissions::PARTNERS, "The office stopped the order: {$reason}.");
        DB::transaction(function () use ($by, $orderId, $reason): void {
            $order = $this->moves->hold($orderId) ?? throw new NotFoundHttpException;
            $this->signedIn->assert($by->id);
            if (! in_array($order->status, SetPartnerStatus::OPEN, true)) {
                throw new ServiceProblem('over', facts: ['order_status' => $order->status]);
            }
            if ($this->people->isOwn($by, $order->ordered_by, $order->person_id)) {
                throw new ServiceProblem('own_order');
            }
            $this->end->handle($order, 'cancelled', 'order_cancelled', "stopped_{$reason}", $by->id, $this->givesBack($order, $reason) ? self::ALL_BP : 0);
        }, 3);
    }

    /** Does all of the money go back by itself, when it is stopped for this reason now? */
    public function givesBack(ServiceOrder $order, string $reason): bool
    {
        return $reason !== self::PATIENT_ASKED || $this->cancel->isFree($order);
    }
}
