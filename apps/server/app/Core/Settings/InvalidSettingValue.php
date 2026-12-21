<?php

declare(strict_types=1);

namespace App\Core\Settings;

use DomainException;
use Illuminate\Database\QueryException;

/**
 * A setting change the admin can fix: wrong type, out of range, scope not allowed, a cross-setting rule, no reason.
 *
 * `problem` names the one kind a caller answers differently: `scope_target_gone` (WP-09 security review 19 Dec,
 * review-B item 2), when the scope target (a role, an area) was deleted after the check and before the write, so the
 * database guard `settings_scope_target_guard` refused the row. Null for every other refusal.
 */
final class InvalidSettingValue extends DomainException
{
    public const string SCOPE_TARGET_GONE = 'scope_target_gone';

    public ?string $problem = null;

    public static function because(string $key, string $problem): self
    {
        return new self("{$key} {$problem}");
    }

    public static function scopeTargetGone(string $key, QueryException $refused): self
    {
        $gone = new self("{$key} its scope target no longer exists", 0, $refused);
        $gone->problem = self::SCOPE_TARGET_GONE;

        return $gone;
    }

    /** True when $e is the database guard's refusal of a missing scope target (SQLSTATE 23503). */
    public static function isScopeTargetGuard(QueryException $e): bool
    {
        return $e->getCode() === '23503' && str_contains($e->getMessage(), 'settings_scope_target_guard');
    }
}
