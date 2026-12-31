<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OfficeOfOrders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * What we owe each partner for paid orders (plan-WP-22 decision 22), read from the orders, as the nightly check of account 2300 does.
 * "Ready": the order is done, or it has ended and its money back is settled. "Waiting": the order is still open, or money is on its way
 * back. Nothing is paid out here, so the sums only grow.
 */
final class OwedPage
{
    public const string URL = '/admin/service-orders/owed';

    private const string PART = 'coalesce(sum(partner_share_taka - partner_back_taka), 0)::bigint';

    private const string IS_READY = "(status = 'completed' OR (status IN ('cancelled','rejected') AND refund_settled_at IS NOT NULL))";

    /** @return array<string, mixed> OfficeOwedPage */
    public function props(User $viewer, Request $request): array
    {
        $sees = OfficeOfOrders::holds($viewer);
        $partners = Partner::query()->select('partners.*')
            ->selectSub(self::paid()->whereColumn('partner_id', 'partners.id')->selectRaw(self::PART)->whereRaw(self::IS_READY), 'ready_taka')
            ->selectSub(self::paid()->whereColumn('partner_id', 'partners.id')->selectRaw(self::PART)->whereRaw('NOT '.self::IS_READY), 'waiting_taka')
            ->whereExists(self::paid()->whereColumn('partner_id', 'partners.id')->selectRaw('1'));
        $all = self::paid()->selectRaw('coalesce(sum(partner_share_taka - partner_back_taka) FILTER (WHERE '.self::IS_READY.'), 0)::bigint AS ready')->selectRaw('coalesce(sum(partner_share_taka - partner_back_taka) FILTER (WHERE NOT '.self::IS_READY.'), 0)::bigint AS waiting')->toBase()->first();

        return [
            'partners' => ListQuery::from($request)->defaultSort('name')->cursor($partners)->through(static fn (Partner $partner): array => [
                'id' => $partner->id, 'name' => $partner->name, 'kind' => $partner->kind, 'status' => $partner->status,
                'readyTaka' => (int) $partner->getAttribute('ready_taka'), 'waitingTaka' => (int) $partner->getAttribute('waiting_taka'),
                'url' => $sees ? OfficePartnerPages::LIST."/{$partner->id}" : null,
            ])->toArray(),
            'readyTaka' => (int) ($all->ready ?? 0),
            'waitingTaka' => (int) ($all->waiting ?? 0),
            'listUrl' => OfficeOrderPages::LIST,
        ];
    }

    /** @return Builder<ServiceOrder> */
    private static function paid(): Builder
    {
        return ServiceOrder::query()->where('partner_share_taka', '>', 0);
    }
}
