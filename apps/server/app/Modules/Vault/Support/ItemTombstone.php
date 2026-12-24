<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;

/**
 * What stays of an uploaded item that is gone for good (plan-WP-18 decisions 19 and 52): the row, because values, alerts
 * and a prescription may point at it, under a fixed title. The callers hold the person row lock and have asked MayDestroy
 * (the erasure has asked for itself); they also log and delete the files.
 */
final class ItemTombstone
{
    /** Stored, not shown: a deleted item is on no page. */
    public const string TITLE = 'Deleted item';

    /** The erasure: the item is deleted and its title gone. `purged_at` stays empty until its files are gone too. */
    public static function bury(VaultItem $item, CarbonImmutable $at): void
    {
        $item->forceFill(['status' => 'deleted', 'deleted_at' => $item->deleted_at ?? $at, 'title' => self::TITLE])->save();
    }

    /** The purge: the files go in this transaction, so the page rows go and the purge never reads the item again. */
    public static function finish(VaultItem $item, CarbonImmutable $at): void
    {
        self::bury($item, $at);
        $item->pages()->delete();
        $item->forceFill(['purged_at' => $at])->save();
    }
}
