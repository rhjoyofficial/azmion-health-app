<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\InviteStaff;
use App\Modules\Foundation\Actions\ReopenInvite;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Actions\SetStaffBmdc;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Actions\UpdateStaffProfile;
use App\Modules\Foundation\Http\Requests\Admin\AdminReasonRequest;
use App\Modules\Foundation\Http\Requests\Admin\ChangeStaffPhoneRequest;
use App\Modules\Foundation\Http\Requests\Admin\InviteStaffRequest;
use App\Modules\Foundation\Http\Requests\Admin\SetStaffBmdcRequest;
use App\Modules\Foundation\Http\Requests\Admin\SetStaffRolesRequest;
use App\Modules\Foundation\Http\Requests\Admin\UpdateStaffProfileRequest;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\StaffApprovals;
use App\Modules\Foundation\Support\StaffEnrolment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-08, the staff pages (plan-WP-09 decisions 35 to 38, 54): the list of staff and partner accounts and one account
 * with its profile, BMDC number, phone, roles and second step. Who may call: the list opens for
 * foundation.users.lock (ADM and OPS; OPS sees no invite and no detail page), the detail page and every write need
 * foundation.roles.manage, the writes the plan marks STEP carry `step_up`; the Actions check all of it again.
 * {staffUser} binds only staff and partner accounts (404 otherwise, decision 38); the system actor is never listed.
 */
final class StaffController
{
    public function __construct(private readonly StaffEnrolment $enrolment) {}

    public function index(Request $request): Response
    {
        $viewer = self::actor($request);
        $held = app(PermissionLookup::class)->permissionsFor($viewer);
        $manages = in_array(PermissionKeys::ROLES_MANAGE, $held, true);
        $unlocks = in_array(PermissionKeys::USERS_UNLOCK, $held, true);

        $page = ListQuery::from($request)
            ->filters([
                'role' => fn (Builder $query, string $code) => $query->whereExists(fn ($grant) => $grant->selectRaw('1')->from('user_roles')
                    ->join('roles', 'roles.id', '=', 'user_roles.role_id')->whereColumn('user_roles.user_id', 'users.id')
                    ->where('roles.code', $code)->whereNull('user_roles.revoked_at')),
                'status' => 'status',
                'q' => fn (Builder $query, string $word) => $query->whereExists(fn ($profile) => $profile->selectRaw('1')->from('staff_profiles')
                    ->whereColumn('staff_profiles.user_id', 'users.id')
                    ->whereRaw("staff_profiles.display_name ILIKE ? ESCAPE '\\'", ['%'.addcslashes($word, '%_\\').'%'])),
            ])
            ->sorts('created_at')
            ->defaultSort('created_at')
            ->pages(AccessGuard::staffAccounts());

        /** @var list<User> $users */
        $users = $page->data;
        $ids = array_map(fn (User $user): string => $user->id, $users);
        $names = self::names($ids);
        $roles = self::rolesOf($ids);
        $enrolled = self::enrolledOf($ids);

        $lock = [];
        $unlock = [];
        foreach ($users as $user) {
            if ($user->id === $viewer->id) {
                continue;
            }
            if ($user->status === 'active' && ($manages || $user->account_kind === 'partner')) {
                $lock[$user->id] = PublicUrl::to("/admin/staff/{$user->id}/lock");
            }
            if ($user->status !== 'active' && $unlocks) {
                $unlock[$user->id] = PublicUrl::to("/admin/staff/{$user->id}/unlock");
            }
        }
        $filter = $request->query('filter');
        $filter = is_array($filter) ? $filter : [];
        $echo = fn (string $name): ?string => is_string($filter[$name] ?? null) ? $filter[$name] : null;

        return Inertia::render('admin/staff/index', [
            'staff' => $page->through(fn (User $user): array => [
                'userId' => $user->id,
                'displayName' => $names[$user->id]['name'] ?? self::masked($user),
                'title' => $names[$user->id]['title'] ?? null,
                'phoneMasked' => self::masked($user),
                'roles' => $roles[$user->id] ?? [],
                'status' => $user->status,
                'enrolled' => in_array($user->id, $enrolled, true),
                'isSample' => (bool) $user->is_sample,
                'showUrl' => $manages ? PublicUrl::to("/admin/staff/{$user->id}") : null,
                // users.last_login_at (WP-07 SignInFlow writes it), read from the same row: no extra query (F-A5).
                'lastSignInAt' => $user->last_login_at === null ? null : DhakaTime::toDhaka($user->last_login_at)->toIso8601String(),
            ])->toArray(),
            'filters' => ['role' => $echo('role'), 'status' => $echo('status'), 'q' => $echo('q')],
            'roleOptions' => $this->roleOptions(),
            'actions' => [
                'invite' => $manages ? PublicUrl::to('/admin/staff') : null,
                'lock' => $lock,
                'unlock' => $unlock,
            ],
        ]);
    }

    public function show(Request $request, User $staffUser, StaffApprovals $approvals): Response
    {
        $viewer = self::actor($request);
        $held = app(PermissionLookup::class)->permissionsFor($viewer);
        $id = $staffUser->id;
        $isSelf = $viewer->id === $id;
        $profile = DB::table('staff_profiles')->where('user_id', $id)->first();
        $twoFactor = DB::table('user_two_factor')->where('user_id', $id)->first();
        $heldRoles = SetStaffRoles::heldRoles($id);
        $codes = array_values($heldRoles);
        sort($codes, SORT_STRING);
        $enrolled = $this->enrolment->isEnrolled($id);
        // Holds or ever held ADM: the same question the writes ask (StaffApprovals::needsSecondAdmin), so the page and
        // the Actions agree (decision A; verifier round 3, R3-L2 for the reopen button).
        $needsApprover = $approvals->needsSecondAdmin($id);
        // A partner account gets no staff role here (decision 37; partner users and their roles come in WP-22, R2-L1).
        $isPartner = $staffUser->account_kind !== 'staff';
        $base = "/admin/staff/{$id}";
        $url = fn (string $path, bool $open): ?string => $open ? PublicUrl::to($base.$path) : null;

        return Inertia::render('admin/staff/show', [
            'profile' => [
                'userId' => $id,
                'displayName' => $profile === null ? self::masked($staffUser) : (string) $profile->display_name,
                'title' => $profile?->title,
                'bmdcNumber' => $profile?->bmdc_number,
                'phoneMasked' => self::masked($staffUser),
                'status' => $staffUser->status,
                'isSample' => (bool) $staffUser->is_sample,
                'version' => $profile === null ? null : ETag::of('staff_profiles', $id, key: 'user_id'),
            ],
            // closedReason only on a partner account, so a staff account's props stay as they were.
            'roles' => ['codes' => $codes, 'rolesVersion' => ETag::ofSet(SetStaffRoles::SET, array_keys($heldRoles))]
                + ($isPartner ? ['closedReason' => 'partner_account'] : []),
            // Giving a role with admin power waits for a second admin when another usable admin exists besides this admin
            // and the account (the owner's decision B; the same question SetStaffRoles asks under its locks).
            'roleOptions' => $isPartner ? [] : $this->roleOptions(app(ActiveAdmins::class)->othersThan($viewer->id, $id) > 0),
            'secondStep' => [
                'method' => $twoFactor === null ? null : (string) $twoFactor->method,
                'enrolled' => $enrolled,
                'enrolUntil' => $twoFactor?->enrol_until === null ? null : (string) $twoFactor->enrol_until,
            ],
            'isSelf' => $isSelf,
            'needsApprover' => $needsApprover,
            // The requests on this account that wait for a second admin (WP-09 security review 19 Dec, FIX-1).
            'approvals' => array_values(StaffApprovalController::rows($viewer,
                array_values(StaffApprovalController::open()->where('target_user_id', $id)->orderBy('created_at')->orderBy('id')->get()->all()))),
            'write' => ['stepUp' => true],
            'actions' => [
                'updateProfile' => PublicUrl::to($base),
                'setBmdc' => $url('/bmdc', ! $isSelf && $profile !== null),
                'changePhone' => $url('/phone', ! $isSelf),
                'setRoles' => $url('/roles', ! $isSelf && ! $isPartner),
                'lock' => $url('/lock', ! $isSelf && $staffUser->status === 'active' && in_array(PermissionKeys::USERS_LOCK, $held, true)),
                'unlock' => $url('/unlock', ! $isSelf && $staffUser->status !== 'active' && in_array(PermissionKeys::USERS_UNLOCK, $held, true)),
                'resetSecondStep' => $url('/reset-second-step', ! $isSelf && in_array(PermissionKeys::SECOND_STEP_RESET, $held, true)),
                // An admin account (holds or ever held ADM) reopens only through a second step reset (ReopenInvite).
                'reopenInvite' => $url('/reopen-invite', ! $isSelf && ! $enrolled && ! $needsApprover && $staffUser->status === 'active'),
                'history' => PublicUrl::to($base.'/history'),
                'back' => PublicUrl::to('/admin/staff'),
                'approvals' => PublicUrl::to('/admin/staff-approvals'),
            ],
        ]);
    }

    public function store(InviteStaffRequest $request, InviteStaff $invite): RedirectResponse
    {
        /** @var list<string> $roles */
        $roles = array_values((array) $request->validated('roles'));
        $user = $invite->handle(self::actor($request), (string) $request->validated('phone'), (string) $request->validated('displayName'),
            self::optional($request, 'title'), self::optional($request, 'email'), $roles, (string) $request->validated('reason'));

        return self::done("/admin/staff/{$user->id}", 'admin_access.toast.staff_invited');
    }

    public function update(UpdateStaffProfileRequest $request, User $staffUser, UpdateStaffProfile $update): RedirectResponse
    {
        $update->handle(self::actor($request), $staffUser, (string) $request->validated('displayName'), self::optional($request, 'title'),
            self::optional($request, 'version'), (string) $request->validated('reason'));

        return self::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.profile_saved');
    }

    public function bmdc(SetStaffBmdcRequest $request, User $staffUser, SetStaffBmdc $set): RedirectResponse
    {
        $set->handle(self::actor($request), $staffUser, self::optional($request, 'bmdcNumber'), self::optional($request, 'version'),
            (string) $request->validated('reason'));

        return self::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.bmdc_saved');
    }

    /**
     * An admin account's number (it holds or ever held ADM, whatever its status) waits for a second admin (a pending
     * request, nothing changes yet; WP-09 security review 19 Dec, FIX-1; verifier round 1, R1-H1; owner's decision A);
     * any other account's number changes at once.
     */
    public function phone(ChangeStaffPhoneRequest $request, User $staffUser, ChangeStaffPhone $change, RequestStaffApproval $ask, StaffApprovals $approvals): RedirectResponse
    {
        $phone = (string) $request->validated('phone');
        $reason = (string) $request->validated('reason');
        if ($approvals->needsSecondAdmin($staffUser->id)) {
            $ask->phoneChange(self::actor($request), $staffUser, $phone, $reason);

            return self::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.approval_requested');
        }
        $change->handle(self::actor($request), $staffUser, $phone, $reason);

        return self::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.phone_changed');
    }

    /**
     * A save that gives admin power while another usable admin exists only sends a request (the owner's decision B):
     * the toast says it waits, and the page shows the request.
     */
    public function roles(SetStaffRolesRequest $request, User $staffUser, SetStaffRoles $set): RedirectResponse
    {
        /** @var list<string> $codes */
        $codes = array_values((array) $request->validated('roles'));
        $waiting = $set->handle(self::actor($request), $staffUser, $codes, self::optional($request, 'rolesVersion'), (string) $request->validated('reason'));

        return self::done("/admin/staff/{$staffUser->id}", $waiting === null ? 'admin_access.toast.roles_saved' : 'admin_access.toast.approval_requested');
    }

    public function reopenInvite(AdminReasonRequest $request, User $staffUser, ReopenInvite $reopen): RedirectResponse
    {
        $reopen->handle(self::actor($request), $staffUser, (string) $request->validated('reason'));

        return self::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.invite_reopened');
    }

    public static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    public static function done(string $path, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(PublicUrl::to($path), 303);
    }

    private static function optional(Request $request, string $field): ?string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : null;
    }

    private static function masked(User $user): string
    {
        $phone = $user->phone_enc;

        return is_string($phone) && $phone !== '' ? BdPhone::mask($phone) : '';
    }

    /**
     * The staff roles an admin may give. With $grantsWait (the staff page, decision B) each option also says whether
     * giving it waits for a second admin: a role with admin power while another usable admin exists.
     *
     * @return list<array{code: string, nameBn: string, nameEn: string, needsEnrolment: bool, waitsForSecondAdmin?: bool}>
     */
    private function roleOptions(?bool $grantsWait = null): array
    {
        $roles = DB::table('roles')->where('account_kind', 'staff')->where('has_login', true)->orderBy('is_system', 'desc')->orderBy('code')
            ->get(['id', 'code', 'name_bn', 'name_en']);
        $managing = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.key', PermissionKeys::ROLES_MANAGE)->pluck('role_permissions.role_id')->map(fn (mixed $id): string => (string) $id)->all();

        return array_values($roles->map(function (object $role) use ($managing, $grantsWait): array {
            $power = $role->code === 'ADM' || in_array((string) $role->id, $managing, true);

            return [
                'code' => (string) $role->code,
                'nameBn' => (string) $role->name_bn,
                'nameEn' => (string) $role->name_en,
                'needsEnrolment' => $power,
            ] + ($grantsWait === null ? [] : ['waitsForSecondAdmin' => $power && $grantsWait]);
        })->all());
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{name: string, title: string|null}>
     */
    private static function names(array $ids): array
    {
        $names = [];
        foreach (DB::table('staff_profiles')->whereIn('user_id', $ids)->get(['user_id', 'display_name', 'title']) as $row) {
            $names[(string) $row->user_id] = ['name' => (string) $row->display_name, 'title' => $row->title === null ? null : (string) $row->title];
        }

        return $names;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, list<string>> user id => active role codes, sorted
     */
    private static function rolesOf(array $ids): array
    {
        $roles = [];
        $rows = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->whereIn('user_roles.user_id', $ids)
            ->whereNull('user_roles.revoked_at')->distinct()->orderBy('roles.code')->get(['user_roles.user_id', 'roles.code']);
        foreach ($rows as $row) {
            $roles[(string) $row->user_id][] = (string) $row->code;
        }

        return $roles;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> the ids whose second step is enrolled
     */
    private static function enrolledOf(array $ids): array
    {
        /** @var list<string> $enrolled */
        $enrolled = DB::table('users')->join('user_two_factor', 'user_two_factor.user_id', '=', 'users.id')
            ->whereIn('users.id', $ids)
            ->where('user_two_factor.enabled', true)->whereNull('user_two_factor.enrol_until')
            ->where(fn ($factor) => $factor
                ->where(fn ($pin) => $pin->where('user_two_factor.method', 'pin')->whereNotNull('users.pin_hash'))
                ->orWhere(fn ($totp) => $totp->where('user_two_factor.method', 'totp')->whereNotNull('user_two_factor.secret_enc')))
            ->pluck('users.id')->map(fn (mixed $id): string => (string) $id)->all();

        return $enrolled;
    }
}
