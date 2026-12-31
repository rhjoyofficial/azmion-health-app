<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;

/**
 * `services.orders` (plan-WP-22, "Data rights"): the orders of one person at labs and pharmacies.
 *
 * A deletion keeps the order and every sum in it, for the years of the money: the books of the partner and ours are made of them. What says
 * something about the person goes: where they live, who came to them, and what was ordered, in words and as the way to the price list. A
 * report is a paper of the health record (vault.items). An order that is not over, or whose money is on its way, holds the deletion up.
 */
final class OrdersSection implements PersonDataSection
{
    public const string KEY = 'services.orders';

    /** What stands in place of the name of a line; the database knows the same words (service_order_items_frozen, 022000). */
    public const string ERASED = '(erased text)';

    private const string MONEY = 'part of the money records, retention.finance.years, plan-WP-22 decision 34';

    public function __construct(private readonly OrdersCopy $copy) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['service_orders', 'service_order_items', 'service_order_events'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $orders = ErasureLog::anonymise($ctx, 'service_orders', <<<'SQL'
            UPDATE service_orders SET address_enc = NULL, upazila_id = NULL, visitor_name_enc = NULL, visitor_phone_enc = NULL
            WHERE person_id = ? AND num_nonnulls(address_enc, upazila_id, visitor_name_enc, visitor_phone_enc) > 0 RETURNING id
            SQL, [$personId]);
        $lines = ErasureLog::anonymise($ctx, 'service_order_items', <<<'SQL'
            UPDATE service_order_items SET name_snapshot = ?, partner_service_id = NULL, medicine_id = NULL, prescription_item_id = NULL
            WHERE name_snapshot <> ? AND order_id IN (SELECT id FROM service_orders WHERE person_id = ?) RETURNING id
            SQL, [self::ERASED, self::ERASED, $personId]);
        $all = ServiceOrder::query()->where('person_id', $personId);

        return (new ErasureReport)
            ->anonymised('service_orders', $orders, ['address_enc', 'upazila_id', 'visitor_name_enc', 'visitor_phone_enc'])
            ->kept('service_orders', $all->count(), self::MONEY)
            ->anonymised('service_order_items', $lines, ['name_snapshot', 'partner_service_id', 'medicine_id', 'prescription_item_id'])
            ->kept('service_order_events', ServiceOrderEvent::query()->whereIn('order_id', $all->select('id'))->count(), self::MONEY);
    }
}
