<?php

declare(strict_types=1);

namespace App\Core\Audit;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use JsonSerializable;
use Stringable;

/**
 * The canonical form of an audit row and its SHA-256 (row_hash, RT-19). The same function runs when the row is
 * written (AuditLogger) and when it is checked (AuditSealer), so each value is first brought to one form:
 * times as UTC with microseconds, uuids lower case, ip as the packed address, JSON with sorted keys.
 * created_at is left out: the database fills it, it is bookkeeping, not evidence.
 */
final class AuditRowHash
{
    /** Column order of the hashed content. Changing it changes every hash: add a new version instead. */
    public const COLUMNS = [
        'id', 'occurred_at', 'actor_user_id', 'actor_role', 'acting_for_person_id', 'device_session_id',
        'action', 'subject_type', 'subject_id', 'before', 'after', 'reason', 'request_id', 'ip',
    ];

    private const VERSION = 'audit-row-v1';

    private const UUID_COLUMNS = ['id', 'actor_user_id', 'acting_for_person_id', 'device_session_id', 'subject_id', 'request_id'];

    /**
     * @param  array<string, mixed>  $row  the COLUMNS; before / after as arrays or as JSON text read back
     * @return string 64 hex characters
     */
    public static function of(array $row): string
    {
        $parts = [self::VERSION];
        foreach (self::COLUMNS as $column) {
            $parts[] = self::canonical($column, $row[$column] ?? null);
        }

        return hash('sha256', self::json($parts));
    }

    /** UTC with microseconds, the form written to occurred_at and read back for the hash. */
    public static function time(DateTimeInterface|string $at): string
    {
        $time = is_string($at) ? CarbonImmutable::parse($at) : CarbonImmutable::instance($at);

        return $time->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Turns a field value into plain JSON data (string, int, float, bool, null, arrays) so that what is stored
     * and what is read back hash the same.
     */
    public static function plain(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => self::time($value),
            is_array($value) => self::sortKeys(array_map(self::plain(...), $value)),
            $value instanceof JsonSerializable => self::plain($value->jsonSerialize()),
            $value instanceof Stringable => (string) $value,
            default => self::plain(json_decode(self::json($value), true)),
        };
    }

    /** JSON with fixed flags: no escaped slashes or unicode, 1.0 stays 1.0. */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function canonical(string $column, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            $column === 'before', $column === 'after' => self::json(self::plain(is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value)),
            $column === 'occurred_at' => self::time(self::text($value)),
            $column === 'ip' => self::ip(self::text($value)),
            in_array($column, self::UUID_COLUMNS, true) => strtolower(self::text($value)),
            default => self::text($value),
        };
    }

    private static function ip(string $ip): string
    {
        $packed = @inet_pton($ip);

        return $packed === false ? $ip : bin2hex($packed);
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value instanceof DateTimeInterface => self::time($value),
            is_scalar($value) || $value instanceof Stringable => (string) $value,
            default => self::json($value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
