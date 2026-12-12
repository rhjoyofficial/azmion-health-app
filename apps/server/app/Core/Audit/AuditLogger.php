<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Time\Clock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of audit_logs (FR-FND-02, NFR-09). Call it inside the same transaction as the change, so the
 * audit row and the change commit or roll back together:
 *
 *   audit('setting.changed', $settingRow, before: ['value' => 10], after: ['value' => 20], reason: null)
 *
 * $before / $after are field => value maps of the CHANGED fields only. Each value is stored by its class
 * (AuditFieldClassifier): clear, "hmac-sha256:<hex>" for personal and health values, "<changed>" for encrypted
 * columns and secrets. No raw personal value ever reaches the table (RT-11).
 */
final class AuditLogger
{
    public const CHANGED = '<changed>';

    public const HMAC_PREFIX = 'hmac-sha256:';

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditContext $context,
        private readonly AuditFieldClassifier $classifier,
    ) {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function audit(string $action, Model $subject, array $before = [], array $after = [], ?string $reason = null): void
    {
        $subjectId = $subject->getKey();
        if (! is_string($subjectId) || ! Str::isUuid($subjectId)) {
            throw new AuditException("audit subject {$subject->getTable()} has no uuid key yet: save it first");
        }

        $occurredAt = $this->clock->now();
        $row = [
            'id' => strtolower((string) Str::uuid7($occurredAt)),
            'occurred_at' => AuditRowHash::time($occurredAt),
            'actor_user_id' => $this->context->actorUserId(),
            'actor_role' => $this->context->actorRole(),
            'acting_for_person_id' => $this->context->actingForPersonId(),
            'device_session_id' => $this->context->deviceSessionId(),
            'action' => $action,
            'subject_type' => $subject->getTable(),
            'subject_id' => strtolower($subjectId),
            'before' => $this->redact($subject, $before),
            'after' => $this->redact($subject, $after),
            'reason' => $reason,
            'request_id' => $this->context->requestId(),
            'ip' => $this->context->ip(),
        ];

        $columns = AuditRowHash::COLUMNS;
        $values = array_map(fn (string $column) => $row[$column], $columns);
        $values[] = AuditRowHash::of($row);

        DB::insert(
            sprintf(
                "INSERT INTO audit_logs (%s, row_hash) VALUES (%s, decode(?, 'hex'))",
                implode(', ', $columns),
                implode(', ', array_fill(0, count($columns), '?')),
            ),
            $values,
        );
    }

    /** The keyed hash stored for a personal value; also how a later legal request finds a value in the log. */
    public function hmac(mixed $value): string
    {
        $plain = AuditRowHash::plain($value);

        return self::HMAC_PREFIX.hash_hmac('sha256', is_string($plain) ? $plain : AuditRowHash::json($plain), $this->key());
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return string|null canonical JSON, or null when no field is given
     */
    private function redact(Model $subject, array $fields): ?string
    {
        if ($fields === []) {
            return null;
        }

        $kept = [];
        foreach ($fields as $field => $value) {
            $kept[$field] = match ($this->classifier->classify($subject, $field, $value)) {
                AuditField::Clear => AuditRowHash::plain($value),
                AuditField::Personal => $value === null ? null : $this->hmac($value),
                AuditField::Redacted => self::CHANGED,
            };
        }

        return AuditRowHash::json(AuditRowHash::plain($kept));
    }

    private function key(): string
    {
        $key = config('core.audit.hmac_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new AuditException('AUDIT_HMAC_KEY is missing or shorter than 32 characters: refusing to write the audit log');
        }
        if ($key === config('app.key')) {
            throw new AuditException('AUDIT_HMAC_KEY must differ from APP_KEY');
        }

        return $key;
    }
}
