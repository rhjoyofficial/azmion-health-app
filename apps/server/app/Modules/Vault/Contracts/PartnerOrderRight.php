<?php

declare(strict_types=1);

namespace App\Modules\Vault\Contracts;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What the record asks the module of the orders before a lab may put a report into it (plan-WP-22 decisions 15 to 17). A lab has no right
 * on a record: it has an order, and the order names the person. So nothing here opens a paper, not even the one just added.
 */
interface PartnerOrderRight
{
    /**
     * The first look, before any transaction: whose record is it, and is there any sense in going on? It holds nothing, so nothing may be
     * written on its word: the transaction that writes asks toAdd() under its locks. Null as there.
     */
    public function mayAdd(User $user, string $orderId): ?ReportOrder;

    /**
     * The order, when this login may add a report to it now. Inside a transaction only: it holds the row of the order until that ends, so
     * the record asks it after its lock of the person. Null: not this partner's, not that far, over for too long, or labs send no reports.
     */
    public function toAdd(User $user, string $orderId): ?ReportOrder;

    /** The same question for the page that adds one, with the name and the age, and a line in the access log of the person. */
    public function toShow(User $user, string $orderId): ?ReportOrder;

    /**
     * May this login take back a report that was added at $keptAt? Null: it does not know this order. False: it is too late for the lab,
     * and the office has to do it. Holds the order as toAdd() does.
     */
    public function toWithdraw(User $user, string $orderId, CarbonImmutable $keptAt): ?bool;

    /** Writes into the history of the order what became of a report, in the transaction of the caller. @param 'report_added'|'report_withdrawn' $word */
    public function note(string $orderId, string $word, User $by): void;

    /**
     * The names of the partners, for "from LAB NAME" at a paper.
     *
     * @param  list<string>  $orderIds
     * @return array<string, string> order id => name
     */
    public function partnerNames(array $orderIds): array;
}
