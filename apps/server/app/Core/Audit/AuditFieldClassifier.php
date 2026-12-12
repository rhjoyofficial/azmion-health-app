<?php

declare(strict_types=1);

namespace App\Core\Audit;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Decides how one field's value may sit in the audit log. Rules, first match wins:
 *  1. encrypted (*_enc, or an encrypted / hashed cast): Redacted. A model cannot overrule this.
 *  2. the model's own declaration (DeclaresAuditFields).
 *  3. secrets (password, *_token, *_secret, *recovery_codes, pin_hash): Redacted.
 *  4. personal names (*_hash, name, phone, email, birth_date, address, nid ...): Personal.
 *  5. clear names (ids, status, kind, type, *_taka, *_bp, is_* / has_*, *_at, *_count, version),
 *     but only when the value has the shape that name promises (an "*_id" holding a national id number is hashed).
 *  6. everything else: Personal. Safe by default: an unknown text field may be health data, and a hash still
 *     proves "it changed" and "it was this value"; the cost is a less readable trail until the model declares it.
 */
final class AuditFieldClassifier
{
    private const SECRET = '/^(password|secret|remember_token|pin_hash)$|_(password|token|secret|recovery_codes)$/';

    private const PERSONAL = '/^(name|phone|email|birth_date|address|nid|national_id|passport_no)$|_(hash|name|phone|email|address|nid)$/';

    public function classify(Model $subject, string $field, mixed $value): AuditField
    {
        if ($this->isEncrypted($subject, $field)) {
            return AuditField::Redacted;
        }

        if ($subject instanceof DeclaresAuditFields && isset($subject->auditFields()[$field])) {
            return $subject->auditFields()[$field];
        }

        if (preg_match(self::SECRET, $field) === 1) {
            return AuditField::Redacted;
        }

        if (preg_match(self::PERSONAL, $field) === 1) {
            return AuditField::Personal;
        }

        return $this->isClearByName($field, $value) ? AuditField::Clear : AuditField::Personal;
    }

    private function isEncrypted(Model $subject, string $field): bool
    {
        if (str_ends_with($field, '_enc')) {
            return true;
        }

        $cast = $subject->getCasts()[$field] ?? '';

        return str_starts_with($cast, 'encrypted') || str_contains($cast, 'AsEncrypted') || $cast === 'hashed';
    }

    private function isClearByName(string $field, mixed $value): bool
    {
        return match (true) {
            $field === 'id' || str_ends_with($field, '_id') => is_int($value) || (is_string($value) && Str::isUuid($value)),
            str_ends_with($field, '_taka'), str_ends_with($field, '_bp'), str_ends_with($field, '_count'),
            $field === 'version', str_ends_with($field, '_version') => is_int($value),
            str_starts_with($field, 'is_'), str_starts_with($field, 'has_') => is_bool($value),
            str_ends_with($field, '_at') => $value instanceof DateTimeInterface || is_string($value),
            in_array($field, ['status', 'kind', 'type', 'locale', 'action'], true),
            str_ends_with($field, '_status'), str_ends_with($field, '_kind'), str_ends_with($field, '_type') => is_string($value) || $value instanceof BackedEnum,
            default => false,
        };
    }
}
