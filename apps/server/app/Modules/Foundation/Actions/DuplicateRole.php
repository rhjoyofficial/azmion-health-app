<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Duplicate role" (plan-WP-09 decision 32, POST /admin/roles): a staff-kind role with a login (HW, OPS, FIN, CE, ML,
 * APR or a custom role), never ADM, never a patient-side, doctor or partner role (role_not_copyable), becomes a new
 * custom role: the code the admin typed (^[A-Z][A-Z0-9]{1,7}$: code_invalid; unique: code_taken), key `custom_<code>`,
 * both names, account kind staff, is_system false, the permission set and the health flag copied, and based_on_role_id
 * the system role the source goes back to, which is the ceiling of every later tick (decision 55). One audit row.
 */
final class DuplicateRole
{
    public const string CODE_PATTERN = '/\A[A-Z][A-Z0-9]{1,7}\z/';

    public const int NAME_MAX = 80;

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccessProblem|ValidationException */
    public function handle(User $actor, Role $source, string $code, string $nameBn, string $nameEn, string $reason): Role
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        if ($source->account_kind !== 'staff' || $source->code === 'ADM' || ! $source->has_login) {
            throw new AccessProblem('role_not_copyable', 422, 'sourceRoleId');
        }
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new AccessProblem('code_invalid', 422, 'code');
        }
        $nameBn = trim($nameBn);
        $nameEn = trim($nameEn);
        foreach (['nameBn' => $nameBn, 'nameEn' => $nameEn] as $field => $name) {
            if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
                throw ValidationException::withMessages([$field => 'A name of 1 to 80 characters is required.']);
            }
        }

        try {
            return DB::transaction(function () use ($source, $code, $nameBn, $nameEn, $reason): Role {
                if (Role::query()->where('code', $code)->orWhere('key', 'custom_'.strtolower($code))->exists()) {
                    throw new AccessProblem('code_taken', 422, 'code');
                }
                $basedOn = $source->is_system ? $source->id : $source->getAttribute('based_on_role_id');
                $copy = Role::query()->create([
                    'key' => 'custom_'.strtolower($code), 'code' => $code, 'account_kind' => 'staff',
                    'name_en' => $nameEn, 'name_bn' => $nameBn, 'is_system' => false, 'has_login' => true,
                    'no_health_data' => (bool) $source->getAttribute('no_health_data'), 'based_on_role_id' => $basedOn,
                ]);
                DB::statement('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, permission_id FROM role_permissions WHERE role_id = ?',
                    [$copy->id, $source->id]);
                $this->audit->audit('role.duplicated', $copy, [], [
                    'code' => $code, 'name_en' => $nameEn, 'name_bn' => $nameBn,
                    'source_role_id' => $source->id, 'based_on_role_id' => $basedOn,
                ], $reason);

                return $copy->refresh();
            }, 2);
        } catch (QueryException $e) {
            // Two copies under one code at once: the unique index decides, the second is told the code is taken.
            if ($e->getCode() === '23505') {
                throw new AccessProblem('code_taken', 422, 'code');
            }
            throw $e;
        }
    }
}
