<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AuditLog;

/**
 * Which files of these records did one actor open, read from the append-only trail? For a page that reminds a person of what
 * they have not looked at yet (first: the documents of a doctor). Only the `file_ids` of the actor's own rows of one action,
 * which the logger stores in clear; never a value, a reason, a time or another person's row.
 *
 * One query on audit_logs_subject_index (subject_type, subject_id, occurred_at) for all records of a page.
 */
final class AuditViewReader
{
    /**
     * @param  list<string>  $subjectIds
     * @return list<string> file ids, in lower case
     */
    public function filesOpenedBy(string $actorUserId, string $action, string $subjectType, array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }
        $rows = AuditLog::query()->toBase()->where('subject_type', $subjectType)->whereIn('subject_id', array_map(strtolower(...), $subjectIds))
            ->where('actor_user_id', strtolower($actorUserId))->where('action', $action)->pluck('after');
        $files = [];
        foreach ($rows as $after) {
            foreach ((array) data_get(json_decode((string) $after, true), 'file_ids', []) as $id) {
                $files[strtolower((string) $id)] = true;
            }
        }

        return array_map(strval(...), array_keys($files));
    }
}
