<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Audit\AuditContext;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\MessageLog;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fixtures of the WP-09 access tests (group B: roles, permission sets, staff). A class, not Pest helper functions, so
 * every test file can use them without two files declaring the same global function (CLAUDE.md trap).
 */
final class AccessFixtures
{
    /** Settings, the permission catalogue with its grants, security templates, areas, the clock, the SMS log. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        return FlowsFixtures::boot($at);
    }

    /**
     * A signed-in staff login (enrolled: a phone, a PIN, its second step row) on the admin surface through a real web
     * device session, current in the AuditContext; with a step-up confirmed now when $stepUp.
     *
     * @param  list<string>  $roles
     */
    public static function actor(array $roles = ['ADM'], bool $stepUp = true): User
    {
        $user = FactorsFixtures::user($roles, kind: 'staff');
        self::signIn($user, $stepUp);

        return $user;
    }

    /** Signs $user in on the admin surface (a new web device session), with a step-up now when $stepUp. */
    public static function signIn(User $user, bool $stepUp = true): DeviceSession
    {
        $device = DeviceSession::factory()->create([
            'user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Chrome',
            'step_up_at' => $stepUp ? CarbonImmutable::now() : null,
        ]);
        app(AuditContext::class)->setDeviceSessionId($device->id);
        test()->actingAs($user)->withSession([
            SignInFlow::SESSION_DEVICE => (string) $device->getKey(),
            SignInFlow::SESSION_SURFACE => Surface::Admin->value,
            SignInFlow::SESSION_LAST_ACTIVITY => CarbonImmutable::now()->getTimestamp(),
        ]);

        return $device;
    }

    /**
     * A staff (or partner) account with roles, a phone, a PIN and an enrolled second step, and a staff profile.
     *
     * @param  list<string>  $roles
     */
    public static function staff(array $roles = ['OPS'], ?string $name = 'Sample Staff', string $kind = 'staff', ?string $bmdc = null): User
    {
        $user = FactorsFixtures::user($roles, kind: $kind);
        if ($name !== null) {
            self::profile($user, $name, $bmdc);
        }

        return $user;
    }

    /** A staff profile row for $user (written by the user itself, so no other account is needed). */
    public static function profile(User $user, string $name, ?string $bmdc = null, ?string $title = null): void
    {
        DB::table('staff_profiles')->insert([
            'user_id' => $user->id, 'display_name' => $name, 'title' => $title, 'bmdc_number' => $bmdc,
            'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
    }

    /** The account's second step is not enrolled: an open enrolment window and no PIN (as an invite leaves it). */
    public static function notEnrolled(User $user, User $openedBy): void
    {
        DB::table('users')->where('id', $user->id)->update(['pin_hash' => null]);
        DB::table('user_two_factor')->where('user_id', $user->id)->update([
            'enrol_until' => CarbonImmutable::now()->addDay()->format('Y-m-d H:i:s.uP'),
            'enrol_opened_by' => $openedBy->id,
        ]);
    }

    public static function role(string $code): Role
    {
        return Role::query()->where('code', $code)->firstOrFail();
    }

    /** @return list<string> the permission keys the role holds, sorted */
    public static function keys(Role|string $role): array
    {
        $id = $role instanceof Role ? $role->id : self::role($role)->id;
        /** @var list<string> $keys */
        $keys = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $id)->orderBy('permissions.key')->pluck('permissions.key')->all();

        return $keys;
    }

    /** The role row's version (decision 53). */
    public static function version(Role|string $role): string
    {
        $id = $role instanceof Role ? $role->id : self::role($role)->id;

        return (string) ETag::of('roles', $id);
    }

    /** The staff profile row's version (key user_id, decision 53). */
    public static function profileVersion(User $user): string
    {
        return (string) ETag::of('staff_profiles', $user->id, key: 'user_id');
    }

    /** The version of a staff user's active roles, as the page shows it (decision 37). */
    public static function rolesVersion(User $user): string
    {
        /** @var list<string> $ids */
        $ids = DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->whereNull('scope_type')
            ->pluck('role_id')->map(fn (mixed $id): string => (string) $id)->all();

        return ETag::ofSet('staff_roles', $ids);
    }

    /**
     * A custom staff role copied by SQL from a system or custom role (code, names, the grants, the health flag and the
     * system role it goes back to), without the Action under test.
     */
    public static function customRole(string $sourceCode, string $code): Role
    {
        $source = self::role($sourceCode);
        $id = (string) DB::table('roles')->insertGetId([
            'key' => 'custom_'.strtolower($code), 'code' => $code, 'account_kind' => 'staff',
            'name_en' => "Custom {$code}", 'name_bn' => "কাস্টম {$code}", 'is_system' => false, 'has_login' => true,
            'no_health_data' => (bool) $source->getAttribute('no_health_data'),
            'based_on_role_id' => $source->is_system ? $source->id : $source->getAttribute('based_on_role_id'),
        ]);
        DB::statement('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, permission_id FROM role_permissions WHERE role_id = ?', [$id, $source->id]);

        return Role::query()->findOrFail($id);
    }

    /** @return list<string> the bodies of the text messages the log holds for $phone (E.164), oldest first */
    public static function texts(string $phone, ?string $templateKey = null): array
    {
        /** @var list<string> $bodies */
        $bodies = MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
            ->when($templateKey !== null, fn ($query) => $query->where('template_key', $templateKey))
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (MessageLog $row): string => (string) $row->body_enc)->all();

        return $bodies;
    }

    /** How many in-app notices with this template key went to $user. */
    public static function notices(User $user, string $key): int
    {
        return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->count();
    }

    /** @return list<object> the audit rows with this action, oldest first */
    public static function audits(string $action): array
    {
        /** @var list<object> $rows */
        $rows = DB::table('audit_logs')->where('action', $action)->orderBy('occurred_at')->orderBy('id')->get()->all();

        return $rows;
    }

    /** The problem code a call refused with (AccessProblem, AuthProblem or StaleWrite), or null when it passed. */
    public static function problem(Closure $call): ?string
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (property_exists($e, 'problem') && is_string($e->problem)) {
                return $e->problem;
            }
            if ($e instanceof StaleWrite) {
                return StaleWrite::CODE;
            }
            throw $e;
        }

        return null;
    }

    /** Sample mode off for this test (real-looking BMDC numbers allowed; decision 35). */
    public static function sampleModeOff(): void
    {
        app(SettingsService::class)->asSystem()->set('system.sample_mode', false, SettingScope::global(), 'Real staff in the test');
    }
}
