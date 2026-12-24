<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Timeline;

use App\Core\Time\Clock;
use App\Modules\Vault\Support\TimelineRef;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one writer of `timeline_entries`, for every module (plan-WP-18 decision 23). Call it in the transaction that writes
 * the record itself. A record has one entry: writing it again changes that entry.
 *
 * The title is the item's own title for an upload and a fixed word for anything else, never what a doctor or somebody else
 * typed.
 */
final class WriteTimelineEntry
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  string  $kind  a word of timeline_entries_kind_check */
    public function handle(string $personId, string $kind, TimelineRef $refType, string $refId, CarbonImmutable $occurredAt, string $title): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $written = DB::affectingStatement(<<<'SQL'
            INSERT INTO timeline_entries AS entry (person_id, occurred_at, kind, ref_type, ref_id, title, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (ref_type, ref_id) DO UPDATE
                SET occurred_at = excluded.occurred_at, kind = excluded.kind, title = excluded.title, updated_at = excluded.updated_at
                WHERE entry.person_id = excluded.person_id
            SQL, [$personId, $occurredAt->format('Y-m-d H:i:s.uP'), $kind, $refType->value, $refId, $title, $now, $now]);
        if ($written !== 1) {
            throw new LogicException('a timeline entry never moves to another person');
        }
    }
}
