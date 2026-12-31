<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions;

use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OrderAccess;

/**
 * The orders of one person, newest first, as this login may see them: a caregiver without the scope `prescriptions` finds no medicine
 * order in the list, not a line that says there is one. Reading for somebody else leaves a line in the access log.
 */
final class MyOrders
{
    public function __construct(private readonly OrderAccess $access, private readonly PersonGuard $guard, private readonly AccessLogger $accessLog) {}

    /** @return Paginated<ServiceOrder> */
    public function page(User $viewer, string $personId, ListQuery $list, ?string $kindLike = null): Paginated
    {
        $basis = $this->access->side($viewer, $personId);
        $orders = ServiceOrder::query()->with('partner')->where('person_id', $personId)
            ->when($basis !== PersonBasis::Own && $this->guard->basisOf($viewer, $personId, Scope::Prescriptions) === null, static fn ($query) => $query->where('kind', '<>', OrderAccess::MEDICINE))
            ->when($kindLike !== null, static fn ($query) => $query->whereLike('kind', $kindLike));
        $page = $list->defaultSort('-created_at')->cursor($orders);
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->logMany(array_map(static fn (ServiceOrder $one): array => ['person' => $personId, 'subject' => $one], $page->data), PersonAccess::accessBasis($basis));
        }

        return $page;
    }

    public function open(User $viewer, string $orderId): ServiceOrder
    {
        $order = $this->access->open($viewer, $orderId);
        $basis = $this->access->side($viewer, $order->person_id);
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->logMany([['person' => $order->person_id, 'subject' => $order]], PersonAccess::accessBasis($basis));
        }

        return $order->load(['partner', 'items', 'events' => static fn ($events) => $events->orderBy('at')->orderBy('id')]);
    }
}
