<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Resources;

use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;

/**
 * What a doctor reads under "Shared with me" (plan-WP-18 decision 42): display name, papers, pictures. Nothing here says that there
 * are other papers, a hidden one or a kept PDF.
 */
final class SharedRecordResource
{
    /** @return array{name: string, itemCount: int, endsAt: string, url: string} */
    public static function personRow(VaultItem $row): array
    {
        $person = self::person($row);

        return ['name' => $person['name'], 'itemCount' => $person['item_count'], 'endsAt' => $person['ends_at'], 'url' => "/console/shared-records/{$person['id']}"];
    }

    /** @return array{id: string, name: string, item_count: int, ends_at: string} `SharedPerson` of the API */
    public static function person(VaultItem $row): array
    {
        return [
            'id' => $row->id,
            'name' => (string) $row->getAttribute('name'),
            'item_count' => (int) $row->getAttribute('item_count'),
            'ends_at' => CarbonImmutable::parse((string) $row->getAttribute('ends_at'))->utc()->toIso8601String(),
        ];
    }

    /** @return array{kind: string, title: string, occurredOn: string, pageCount: int, url: string} */
    public static function itemRow(VaultItem $item): array
    {
        $row = self::item($item);

        return [
            'kind' => $row['kind'], 'title' => $row['title'], 'occurredOn' => $row['occurred_on'], 'pageCount' => $row['page_count'],
            'url' => "/console/shared-records/{$item->person_id}/items/{$item->id}",
        ];
    }

    /** @return array{id: string, kind: string, title: string, occurred_on: string, page_count: int} `SharedItem` of the API */
    public static function item(VaultItem $item): array
    {
        return [...self::paper($item), 'page_count' => (int) $item->getAttribute('pages_count')];
    }

    /** @return array{id: string, kind: string, title: string, occurred_on: string} */
    public static function paper(VaultItem $item): array
    {
        return ['id' => $item->id, 'kind' => $item->kind, 'title' => (string) $item->title, 'occurred_on' => CarbonImmutable::parse((string) $item->occurred_on)->format('Y-m-d')];
    }
}
