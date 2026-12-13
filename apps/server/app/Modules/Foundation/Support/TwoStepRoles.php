<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Who may have two-step sign-in off (CR-05, plan-WP-07 decisions 17 and 19, R11, R17): only a user holding at least
 * one active role, every one of them on `two_step.roles_may_disable`. A user with no active role may not.
 * Read with fresh() (committed values) because the callers decide inside their transactions.
 */
final class TwoStepRoles
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return list<string> the active role codes of the user, sorted */
    public function activeCodes(string $userId): array
    {
        /** @var list<string> $codes */
        $codes = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->whereNull('user_roles.revoked_at')
            ->orderBy('roles.code')->distinct()->pluck('roles.code')->map(fn (mixed $code): string => (string) $code)->all();

        return $codes;
    }

    /** @return list<string> the codes whose holders may turn two-step off, as in force now */
    public function mayDisableList(): array
    {
        $list = $this->settings->fresh('two_step.roles_may_disable');

        return is_array($list) ? array_values(array_map(fn (mixed $code): string => (string) $code, $list)) : [];
    }

    /** @param list<string> $codes */
    public function mayDisable(array $codes): bool
    {
        return $codes !== [] && array_diff($codes, $this->mayDisableList()) === [];
    }

    /** users.two_factor_required: the user holds a role off the current list (or no role at all). */
    public function required(string $userId): bool
    {
        return ! $this->mayDisable($this->activeCodes($userId));
    }
}
