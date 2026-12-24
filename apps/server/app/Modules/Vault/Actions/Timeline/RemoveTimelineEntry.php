<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Timeline;

use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;

/** Takes the entry of a record off the timeline (plan-WP-18 decision 23); a record without one is no mistake. */
final class RemoveTimelineEntry
{
    public function handle(TimelineRef $refType, string $refId): void
    {
        TimelineEntry::query()->where('ref_type', $refType->value)->where('ref_id', $refId)->delete();
    }
}
