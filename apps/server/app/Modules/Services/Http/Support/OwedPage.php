<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OfficeOfOrders;
use Illuminate\Http\Request;

/**
 * What we owe each partner for paid orders (plan-WP-22 decision 22), read from the orders, as the nightly check of account 2300 does.
 * "Ready": the order is done, or it has ended and its money back is settled. "Waiting": the order is still open, or money is on its way
 * back. Nothing is paid out here, so the sums only grow.
 */
final class OwedPage
{
    public const string URL = '/admin/service-orders/owed';

    private const string IS_READY = "(status = 'completed' OR (status IN ('cancelled','rejected') AND refund_settled_at IS NOT NULL))";

    /** @return array<string, mixed> OfficeOwedPage */
    public function props(User $viewer, Request $request): array
    {
        $sees = OfficeOfOrders::holds($viewer);
        $owed = self::owed();
        $partners = Partner::query()->whereIn('id', array_keys($owed));

        return [
            'partners' => ListQuery::from($request)->defaultSort('name')->cursor($partners)->through(static fn (Partner $partner): array => [
                'id' => $partner->id, 'name' => $partner->name, 'kind' => $partner->kind, 'status' => $partner->status,
                'readyTaka' => $owed[$partner->id]['ready'], 'waitingTaka' => $owed[$partner->id]['waiting'],
                'url' => $sees ? OfficePartnerPages::LIST."/{$partner->id}" : null,
            ])->toArray(),
            'readyTaka' => array_sum(array_column($owed, 'ready')),
            'waitingTaka' => array_sum(array_column($owed, 'waiting')),
            'listUrl' => OfficeOrderPages::LIST,
        ];
    }

    /**
     * The money of every partner that has a paid order, added up once for the rows and for the sum of all. Partner by partner, so that the
     * database reads service_orders_partner_money_index alone: over the whole table at once it would rather read the table.
     *
     * @return array<string, array{ready: int, waiting: int}> by partner
     */
    private static function owed(): array
    {
        $part = 'sum(partner_share_taka - partner_back_taka) FILTER (WHERE ';
        $sums = ServiceOrder::query()->whereColumn('partner_id', 'partners.id')->where('partner_share_taka', '>', 0)
            ->selectRaw('count(*) AS paid')
            ->selectRaw("coalesce({$part}".self::IS_READY.'), 0)::bigint AS ready')
            ->selectRaw("coalesce({$part}NOT ".self::IS_READY.'), 0)::bigint AS waiting');
        $owed = [];
        foreach (Partner::query()->toBase()->joinLateral($sums, 'owed')->where('owed.paid', '>', 0)->get(['partners.id', 'owed.ready', 'owed.waiting']) as $row) {
            $owed[(string) $row->id] = ['ready' => (int) $row->ready, 'waiting' => (int) $row->waiting];
        }

        return $owed;
    }
}
