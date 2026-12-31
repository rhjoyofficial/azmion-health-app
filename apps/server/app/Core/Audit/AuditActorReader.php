<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AuditLog;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;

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

    /** How many rows of the log lead to this person: what their login did, and what others did for them. */
    public function countOf(string $personId, ?string $userId): int
    {
        $ids = array_map(strtolower(...), array_filter([$userId], is_string(...)));

        return AuditLog::query()->toBase()
            ->where(fn (Builder $rows) => $rows->where('acting_for_person_id', strtolower($personId))->orWhereIn('actor_user_id', $ids))->count();
    }

    /**
     * How many rows of this action about this record wrote $value into $field, from $since on. $value is what the log
     * stores: an id as it is, a field that is not clear as AuditLogger::hmac() of its value.
     */
    public function countWritten(string $subjectType, string $subjectId, string $action, string $field, string $value, ?DateTimeInterface $since = null): int
    {
        $rows = AuditLog::query()->toBase()->where('subject_type', $subjectType)->where('subject_id', strtolower($subjectId))->where('action', $action)
            ->whereRaw('after ->> ?::text = ?', [$field, $value]);
        if ($since !== null) {
            $rows->where('occurred_at', '>=', AuditRowHash::time($since));
        }

        return $rows->count();
    }

    /** The time of the last line up to this moment, whoever wrote it: so far a database that came back from a copy reaches (restore:replay). */
    public function lastBefore(DateTimeInterface $moment): ?string
    {
        $at = AuditLog::query()->toBase()->where('occurred_at', '<=', AuditRowHash::time($moment))->max('occurred_at');

        return is_string($at) ? $at : null;
    }

    /** The id of the newest row of this action about this record, for a later row that names the one before it. */
    public function lastId(string $subjectType, string $subjectId, string $action): ?string
    {
        $id = AuditLog::query()->toBase()->where('subject_type', $subjectType)->where('subject_id', strtolower($subjectId))->where('action', $action)
            ->orderByDesc('occurred_at')->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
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
