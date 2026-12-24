<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Resources;

use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\OpenedPaper;
use App\Modules\Vault\Support\OwnSideOfPaper;

/**
 * A paper as the apps get it: the schemas VaultItem and VaultItemOwn of openapi.yaml, which name the reason for each field and
 * its place in FHIR (plan-WP-18 decisions 56 and 60).
 */
final class VaultItemResource
{
    /**
     * A row of a list.
     *
     * @return array<string, mixed>
     */
    public static function row(VaultItem $item, int $pages): array
    {
        return [
            'id' => $item->id,
            'kind' => $item->kind,
            'title' => $item->title,
            'occurred_on' => $item->occurred_on->format('Y-m-d'),
            'page_count' => $pages,
        ];
    }

    /**
     * One opened paper.
     *
     * @param  list<array{page: int, width: int, height: int, url: string}>  $pages
     * @param  OwnSideOfPaper|null  $own  for the own side only
     * @return array<string, mixed>
     */
    public static function opened(OpenedPaper $paper, array $pages, ?OwnSideOfPaper $own): array
    {
        $body = [...self::row($paper->item, count($pages)), 'pages' => $pages, 'may_download' => $paper->mayDownload()];

        return $own === null ? $body : [
            ...$body,
            'source' => $paper->item->source,
            'uploaded_by' => $own->uploadedByName,
            'original' => $own->original,
            'duplicate_of' => $own->duplicate === null ? null : ['id' => $own->duplicate->id, 'title' => $own->duplicate->title],
            'hidden_rule_id' => $own->hidden['ruleId'] ?? null,
        ];
    }
}
