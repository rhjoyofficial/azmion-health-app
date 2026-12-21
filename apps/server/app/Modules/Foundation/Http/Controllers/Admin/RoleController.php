<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Actions\DeleteCustomRole;
use App\Modules\Foundation\Actions\DuplicateRole;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Http\Requests\Admin\AdminReasonRequest;
use App\Modules\Foundation\Http\Requests\Admin\DuplicateRoleRequest;
use App\Modules\Foundation\Http\Requests\Admin\SaveRolePermissionsRequest;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\ProtectedPermissions;
use App\Modules\Foundation\Support\RoleCeiling;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-07, the role editor (plan-WP-09 decisions 29 to 33, 55): the list of roles with a login, one role's permission set
 * with what may and may not be ticked, and its three writes. Who may call: the routes carry `can:foundation.roles.manage`
 * and `step_up` on every write; the Actions check both again with the reason. A refusal is an AccessProblem (problem+json
 * with `code`, or back to the form with the words), a stale page the `stale_write` of decision 53.
 */
final class RoleController
{
    /** Role order of the matrix letters (database/data/permission-matrix.php; RoleCeiling reads the same order). */
    private const array MATRIX_ROLES = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

    public function index(Request $request): Response
    {
        $page = ListQuery::from($request)
            ->filters(['kind' => 'account_kind'])
            ->sorts('code')
            ->defaultSort('code')
            ->pages(Role::query()->where('has_login', true)->select('roles.*')->selectSub(self::holders(), 'holder_count'));

        return Inertia::render('admin/roles/index', [
            'roles' => $page->through(fn (Role $role): array => self::row($role))->toArray(),
            'actions' => ['duplicate' => PublicUrl::to('/admin/roles')],
        ]);
    }

    public function show(Role $adminRole, ProtectedPermissions $protected, RoleCeiling $ceiling): Response
    {
        $role = Role::query()->whereKey($adminRole->id)->select('roles.*')->selectSub(self::holders(), 'holder_count')->firstOrFail();
        $isFixed = $role->code === 'ADM' || ! $role->has_login;
        /** @var list<string> $held */
        $held = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $role->id)->pluck('permissions.key')->map(fn (mixed $key): string => (string) $key)->all();
        $basedOnId = $role->getAttribute('based_on_role_id');
        $basedOn = is_string($basedOnId) ? Role::query()->whereKey($basedOnId)->first() : null;
        $translator = app('translator');
        $letters = self::matrixLetters($role);

        $permissions = DB::table('permissions')->orderBy('module')->orderBy('key')->get(['key', 'module', 'touches_health_data'])
            ->map(function (object $permission) use ($role, $held, $protected, $ceiling, $translator, $letters): array {
                $key = (string) $permission->key;
                $granted = in_array($key, $held, true);

                return [
                    'key' => $key,
                    'label' => ['bn' => (string) $translator->get("permissions.{$key}", [], 'bn'), 'en' => (string) $translator->get("permissions.{$key}", [], 'en')],
                    'module' => (string) $permission->module,
                    'granted' => $granted,
                    'touchesHealthData' => (bool) $permission->touches_health_data,
                    'protected' => $protected->refused($role, $granted ? [] : [$key], $granted ? [$key] : [], $held) !== null,
                    'outsideCeiling' => ! $ceiling->allows($role, $key),
                    'letter' => $letters[$key] ?? null,
                ];
            })->all();

        $base = '/admin/roles/'.$role->id;

        return Inertia::render('admin/roles/show', [
            'role' => self::row($role) + [
                'basedOn' => $basedOn === null ? null : ['id' => $basedOn->id, 'code' => $basedOn->code, 'nameBn' => $basedOn->name_bn, 'nameEn' => $basedOn->name_en],
                'noHealthData' => (bool) $role->getAttribute('no_health_data'),
                'isFixed' => $isFixed,
            ],
            'version' => (string) ETag::of('roles', $role->id),
            'permissions' => $permissions,
            'write' => ['stepUp' => true],
            'actions' => [
                'savePermissions' => $isFixed ? null : PublicUrl::to($base.'/permissions'),
                'delete' => ! $role->is_system && (int) $role->getAttribute('holder_count') === 0 && ! self::everUsed($role->id) ? PublicUrl::to($base) : null,
                'history' => PublicUrl::to($base.'/history'),
                'back' => PublicUrl::to('/admin/roles'),
            ],
        ]);
    }

    public function updatePermissions(SaveRolePermissionsRequest $request, Role $adminRole, UpdateRolePermissions $update): RedirectResponse
    {
        /** @var list<string> $add */
        $add = array_values((array) $request->validated('add'));
        /** @var list<string> $remove */
        $remove = array_values((array) $request->validated('remove'));
        $update->handle(self::actor($request), $adminRole, $add, $remove, (string) $request->validated('version'), (string) $request->validated('reason'));

        return self::done(PublicUrl::to('/admin/roles/'.$adminRole->id), 'admin_access.toast.permissions_saved');
    }

    public function store(DuplicateRoleRequest $request, DuplicateRole $duplicate): RedirectResponse
    {
        $source = Role::query()->findOrFail((string) $request->validated('sourceRoleId'));
        $copy = $duplicate->handle(self::actor($request), $source, (string) $request->validated('code'),
            (string) $request->validated('nameBn'), (string) $request->validated('nameEn'), (string) $request->validated('reason'));

        return self::done(PublicUrl::to('/admin/roles/'.$copy->id), 'admin_access.toast.role_duplicated');
    }

    public function destroy(AdminReasonRequest $request, Role $adminRole, DeleteCustomRole $delete): RedirectResponse
    {
        $delete->handle(self::actor($request), $adminRole, (string) $request->validated('reason'));

        return self::done(PublicUrl::to('/admin/roles'), 'admin_access.toast.role_deleted');
    }

    /** @return array<string, mixed> RoleRow of types/admin-pages.d.ts */
    private static function row(Role $role): array
    {
        return [
            'id' => $role->id,
            'code' => $role->code,
            'nameBn' => $role->name_bn,
            'nameEn' => $role->name_en,
            'accountKind' => $role->account_kind,
            'isSystem' => $role->is_system,
            'holderCount' => (int) $role->getAttribute('holder_count'),
            'showUrl' => PublicUrl::to('/admin/roles/'.$role->id),
        ];
    }

    /**
     * The permission matrix letter of the role for every key (RolePermissionRow.letter, step 4 F-A3): A, S, R or O as
     * written (a trailing note mark dropped), N for N and `-`. A custom role reads the column of the system role it
     * goes back to (roles.based_on_role_id, the ceiling rule of decision 55); a role with no column gets no letters.
     *
     * @return array<string, string> key => letter
     */
    private static function matrixLetters(Role $role): array
    {
        $code = $role->is_system ? (string) $role->code
            : (string) DB::table('roles')->where('id', $role->getAttribute('based_on_role_id'))->value('code');
        $column = array_search($code, self::MATRIX_ROLES, true);
        if ($column === false) {
            return [];
        }
        /** @var list<array{key: string, letters: string}> $rows */
        $rows = require database_path('data/permission-matrix.php');
        $letters = [];
        foreach ($rows as $row) {
            $cell = explode(' ', $row['letters'])[$column] ?? '-';
            $letters[$row['key']] = in_array($cell[0], ['A', 'S', 'R', 'O'], true) ? $cell[0] : 'N';
        }

        return $letters;
    }

    /** How many accounts hold the role now (active grants, each account once). */
    private static function holders(): Builder
    {
        return DB::table('user_roles')->selectRaw('count(DISTINCT user_roles.user_id)')
            ->whereColumn('user_roles.role_id', 'roles.id')->whereNull('user_roles.revoked_at');
    }

    private static function everUsed(string $roleId): bool
    {
        return DB::table('user_roles')->where('role_id', $roleId)->exists()
            || DB::table('settings')->where('scope_type', 'role')->where('scope_id', $roleId)->exists();
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function done(string $to, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse($to, 303);
    }
}
