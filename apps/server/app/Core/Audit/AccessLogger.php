<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Time\Clock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of access_logs: one row per read of a sensitive record (vault item opened, history viewed),
 * the source of "who saw my data" (spec/02, 03 section 8.7). Reader, role and ip come from AuditContext.
 *
 *   log($personId, $vaultItem, AccessBasis::Consult)
 *   log($personId, $vaultItem, AccessBasis::Emergency, $emergencyAccessId)
 */
final class AccessLogger
{
    public function __construct(private readonly Clock $clock, private readonly AuditContext $context) {}

    public function log(string $personId, Model $subject, AccessBasis $basis, ?string $emergencyAccessId = null): void
    {
        $this->write([['person' => $personId, 'subject' => $subject]], $basis, $emergencyAccessId);
    }

    /**
     * The reads of one page of a list, in one insert: all of them or none. No read, no row. An emergency read is always one alone.
     *
     * @param  list<array{person: string, subject: Model}>  $reads
     */
    public function logMany(array $reads, AccessBasis $basis): void
    {
        if ($reads !== []) {
            $this->write($reads, $basis, null);
        }
    }

    /** @param  non-empty-list<array{person: string, subject: Model}>  $reads */
    private function write(array $reads, AccessBasis $basis, ?string $emergencyAccessId): void
    {
        $userId = $this->context->actorUserId();
        $role = $this->context->actorRole();
        if ($userId === null || $role === null) {
            throw new AuditException('an access log row needs the signed-in user and the role they read as (AuditContext::setActorRole)');
        }

        if (($basis === AccessBasis::Emergency) !== ($emergencyAccessId !== null)) {
            throw new AuditException('the emergency access id is required with basis "emergency" and refused with any other basis');
        }

        $occurredAt = $this->clock->now();
        $rows = [];
        foreach ($reads as ['person' => $personId, 'subject' => $subject]) {
            $subjectId = $subject->getKey();
            $ids = ['person id' => $personId, 'subject id' => $subjectId];
            if ($emergencyAccessId !== null) {
                $ids['emergency access id'] = $emergencyAccessId;
            }
            foreach ($ids as $what => $id) {
                if (! is_string($id) || ! Str::isUuid($id)) {
                    throw new AuditException("access log {$what} must be a uuid");
                }
            }
            $rows[] = [
                'id' => (string) Str::uuid7($occurredAt),
                'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
                'user_id' => $userId,
                'role' => $role,
                'person_id' => strtolower($personId),
                'subject_type' => $subject->getTable(),
                'subject_id' => strtolower((string) $subjectId),
                'basis' => $basis->value,
                'emergency_access_id' => $emergencyAccessId === null ? null : strtolower($emergencyAccessId),
                'ip' => $this->context->ip(),
            ];
        }

        DB::table('access_logs')->insert($rows);
    }
}
