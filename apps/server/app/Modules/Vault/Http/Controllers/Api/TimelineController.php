<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Timeline\ReadTimeline;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The patient app twin of TimelineController: the schema TimelineEntry. */
final class TimelineController
{
    public function index(Request $request, ReadTimeline $timeline): JsonResponse
    {
        $entries = $timeline->handle(VaultPages::user($request), BindPerson::person($request)->id, VaultListQuery::from($request));
        VaultPages::logRead($request);

        return response()->json($entries->through(fn (TimelineEntry $entry): array => [
            'kind' => $entry->kind,
            'title' => $entry->title,
            'occurred_on' => DhakaTime::date($entry->occurred_at),
            'item_id' => $entry->ref_type === TimelineRef::VaultItem->value ? $entry->ref_id : null,
        ])->toArray())->header('Cache-Control', 'no-store');
    }
}
