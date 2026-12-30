<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Timeline\ReadTimeline;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\Request;
use Inertia\Response;

/** The health timeline of a person (plan-WP-18 decision 24). */
final class TimelineController
{
    public function index(Request $request, ReadTimeline $timeline): Response
    {
        $person = BindPerson::person($request);
        $entries = $timeline->handle(VaultPages::user($request), $person->id, VaultListQuery::from($request));
        VaultPages::logRead($request);

        return VaultPages::patient('timeline', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'entries' => $entries->through(fn (TimelineEntry $entry): array => [
                'kind' => $entry->kind,
                'title' => $entry->title,
                'occurredOn' => DhakaTime::date($entry->occurred_at),
                'url' => match ($entry->ref_type) {
                    TimelineRef::VaultItem->value => VaultAddress::item($person->id, $entry->ref_id),
                    TimelineRef::Prescription->value => VaultAddress::prescription($entry->ref_id),
                    default => null,
                },
            ])->toArray(),
            'backUrl' => VaultAddress::of($person->id),
        ]);
    }
}
