<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;

/** The reports of one order as plain values, for the module of the orders (plan-WP-22 decision 15). Nothing here opens a picture. */
final class LabReports
{
    public function __construct(private readonly VaultAccess $access) {}

    /**
     * For the page of the lab and of the office: that a report is there, never what it says.
     *
     * @return list<array{id: string, keptAt: CarbonImmutable, pages: int, withdrawnAt: CarbonImmutable|null}>
     */
    public static function ofOrder(string $orderId): array
    {
        return array_values(VaultItem::query()->where('service_order_id', $orderId)->where('source', 'partner_lab')->withCount('pages')->orderBy('created_at')->orderBy('id')->get()
            ->map(static fn (VaultItem $item): array => ['id' => $item->id, 'keptAt' => $item->created_at, 'pages' => (int) $item->getAttribute('pages_count'), 'withdrawnAt' => $item->withdrawn_at])->all());
    }

    /**
     * For the page of the patient: only what this reader may open in the record.
     *
     * @return list<array{title: string, url: string}>
     */
    public function readable(User $viewer, string $personId, string $orderId): array
    {
        return array_values($this->access->items($viewer, $personId)->where('vault_items.person_id', $personId)->where('vault_items.service_order_id', $orderId)
            ->orderBy('vault_items.created_at')->get(['vault_items.id', 'vault_items.title'])
            ->map(static fn (VaultItem $item): array => ['title' => $item->title, 'url' => VaultAddress::item($personId, $item->id)])->all());
    }
}
