<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Foundation\FactorsServiceProvider;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\TotpService;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Fixtures for the WP-07 group B (sign-in factors) tests. A class, not Pest helper functions, so every test file
 * can use them without two files declaring the same global function (CLAUDE.md trap).
 */
final class FactorsFixtures
{
    public const string PIN = '482916';

    public const string OTHER_PIN = '730158';

    public const string TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /**
     * The settings definitions, and the group B provider. The provider is registered here only until the lead adds
     * FactorsServiceProvider to bootstrap/providers.php; then this call is a no-op (Laravel registers a provider once).
     */
    public static function boot(): void
    {
        app()->register(FactorsServiceProvider::class);
        test()->seed(SettingDefinitionSeeder::class);
    }

    /**
     * A login with roles, a phone, a PIN and its second step row.
     *
     * @param  list<string>  $roles  role codes (PAT, DOC, OPS ...); the account kind follows the first one
     */
    public static function user(
        array $roles = ['PAT'],
        ?string $pin = self::PIN,
        string $method = 'pin',
        bool $twoStepOn = true,
        ?string $kind = null,
    ): User {
        $kind ??= $roles === [] ? 'patient' : (string) Role::query()->where('code', $roles[0])->value('account_kind');
        $factory = User::factory()->kind($kind)->withPhone();
        if ($pin !== null) {
            $factory = $factory->withPin($pin);
        }
        $user = $factory->create();

        foreach ($roles as $code) {
            UserRole::factory()->code($code)->create(['user_id' => $user->id]);
        }
        UserTwoFactor::factory()->create([
            'user_id' => $user->id,
            'method' => $method,
            'secret_enc' => $method === 'totp' ? self::TOTP_SECRET : null,
            'enabled' => $twoStepOn,
            'disabled_at' => $twoStepOn ? null : CarbonImmutable::now(),
            'disabled_reason' => $twoStepOn ? null : 'user',
        ]);

        return $user->refresh();
    }

    /** A live web device session of the user, made current in the AuditContext; optionally with a step-up at $stepUpAt. */
    public static function device(User $user, ?CarbonImmutable $stepUpAt = null, bool $current = true): DeviceSession
    {
        $device = DeviceSession::factory()->create([
            'user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Chrome',
            'step_up_at' => $stepUpAt, 'trusted_at' => CarbonImmutable::now(),
            'trust_token_hash' => random_bytes(32),
        ]);
        if ($current) {
            app(AuditContext::class)->setDeviceSessionId($device->id);
        }

        return $device;
    }

    /** Sign in as the user on a fresh device with a step-up done now (the gate says fresh). */
    public static function actWithStepUp(User $user): DeviceSession
    {
        test()->actingAs($user);

        return self::device($user, CarbonImmutable::now());
    }

    /** The authenticator code of the secret at the clock's current step (+ $offset steps). */
    public static function totpCode(int $offset = 0, string $secret = self::TOTP_SECRET): string
    {
        $totp = app(TotpService::class);

        return $totp->codeAt($secret, $totp->currentStep() + $offset);
    }

    /** The AuthProblem the call threw, or null when it passed. */
    public static function problem(\Closure $call): ?AuthProblem
    {
        try {
            $call();
        } catch (AuthProblem $problem) {
            return $problem;
        }

        return null;
    }

    /** @return list<string> the events of the user, oldest first */
    public static function events(User $user, ?string $event = null): array
    {
        /** @var list<string> $events */
        $events = DB::table('auth_events')->where('user_id', $user->id)
            ->when($event !== null, fn ($query) => $query->where('event', $event))
            ->orderBy('occurred_at')->orderBy('id')->pluck('event')->all();

        return $events;
    }

    /** @return list<string> audit actions about the subject id, oldest first */
    public static function audits(string $subjectId): array
    {
        /** @var list<string> $actions */
        $actions = DB::table('audit_logs')->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();

        return $actions;
    }

    /**
     * For tests of other features that change settings as a signed-in user (WP-05 tests): that user may edit every
     * setting and has a fresh step-up. The real checks have their own test (SettingsStepUpEnforcementTest).
     */
    public static function allowSettings(): void
    {
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return PermissionKeys::all();
            }
        });
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
    }

    /**
     * The signed-in user holds exactly these permission keys (through the Gate's PermissionLookup).
     *
     * @param  list<string>  $keys
     */
    public static function permissions(array $keys): void
    {
        app()->instance(PermissionLookup::class, new class($keys) implements PermissionLookup
        {
            /** @param list<string> $keys */
            public function __construct(private readonly array $keys) {}

            public function permissionsFor(User $user): array
            {
                return $this->keys;
            }
        });
    }
}
