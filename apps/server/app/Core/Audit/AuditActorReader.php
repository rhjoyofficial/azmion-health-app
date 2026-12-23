<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AuditLog;
use DateTimeInterface;

/**
 * What one actor did lately, read from the append-only audit trail (audit_logs: no UPDATE, DELETE or TRUNCATE), for a
 * rule that must rest on facts no one can edit (first: item 8 of the owner's decision B, AdminGrantCooling). Only the
 * action, the subject and the time of the actor's rows of the given actions after a moment, newest first; never a
 * value, the ip, the request id, the device session or the row hash.
 *
 * One query on audit_logs_actor_index (actor_user_id, occurred_at DESC), pruned to the partitions after that moment.
 * An actor's admin actions in a few days are few, so the rows come back whole.
 *
 * @phpstan-type AuditActorRow array{action: string, subject_type: string, subject_id: string, occurred_at: string}
 */
final class AuditActorReader
{
    /** For the list of what an erasure keeps (plan-WP-08 decision 33): no other code may write the name of the log. */
    public const string TABLE = 'audit_logs';

    /** How many acts of this login the log holds. */
    public function countOf(string $actorUserId): int
    {
        return AuditLog::query()->toBase()->where('actor_user_id', strtolower($actorUserId))->count();
    }

    /**
     * @param  list<string>  $actions
     * @return list<AuditActorRow>
     */
    public function since(string $actorUserId, array $actions, DateTimeInterface $after): array
    {
        $rows = AuditLog::query()->toBase()
            ->where('actor_user_id', strtolower($actorUserId))
            ->whereIn('action', $actions)
            ->where('occurred_at', '>', AuditRowHash::time($after))
            ->orderByDesc('occurred_at')
            ->get(['action', 'subject_type', 'subject_id', 'occurred_at']);

        return array_values($rows->map(fn (object $row): array => [
            'action' => (string) $row->action,
            'subject_type' => (string) $row->subject_type,
            'subject_id' => strtolower((string) $row->subject_id),
            'occurred_at' => AuditRowHash::time((string) $row->occurred_at),
        ])->all());
    }
}
