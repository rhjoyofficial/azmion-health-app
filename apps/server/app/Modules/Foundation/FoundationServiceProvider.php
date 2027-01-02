<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\SessionTimeouts;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Health\HealthCheck;
use App\Core\Http\ProblemDetails;
use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\Settings\Contracts\ScopeTargets;
use App\Models\User;
use App\Modules\Foundation\Backups\MomentOfTheSource;
use App\Modules\Foundation\Backups\QuietMoment;
use App\Modules\Foundation\Console\AdminBack;
use App\Modules\Foundation\Console\AdminFirst;
use App\Modules\Foundation\Console\BackupBegin;
use App\Modules\Foundation\Console\BackupEnd;
use App\Modules\Foundation\Console\BackupFiles;
use App\Modules\Foundation\Console\RestoreCheckCommand;
use App\Modules\Foundation\Console\RestoreDoorCommand;
use App\Modules\Foundation\Console\RestoreReplay;
use App\Modules\Foundation\Console\WatchServices;
use App\Modules\Foundation\DataRights\StaffDataSection;
use App\Modules\Foundation\Fraud\DeviceLogins;
use App\Modules\Foundation\Fraud\FraudRule;
use App\Modules\Foundation\Fraud\ManyAccountsOnOneDevice;
use App\Modules\Foundation\Fraud\MarkedDevices;
use App\Modules\Foundation\Http\Middleware\EnsureDeviceSessionActive;
use App\Modules\Foundation\Http\Middleware\EnsureSurface;
use App\Modules\Foundation\Http\Middleware\EnsureTokenFresh;
use App\Modules\Foundation\Http\Middleware\GuestSurface;
use App\Modules\Foundation\Http\Middleware\IdleTimeout;
use App\Modules\Foundation\Http\Middleware\Landing;
use App\Modules\Foundation\Http\Middleware\NoStore;
use App\Modules\Foundation\Models\Permission;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Retention\FormerLogins;
use App\Modules\Foundation\Retention\OldBackupRuns;
use App\Modules\Foundation\Retention\OldDevices;
use App\Modules\Foundation\Retention\OldFraudSignals;
use App\Modules\Foundation\Retention\OldServiceChecks;
use App\Modules\Foundation\Support\AccessToken;
use App\Modules\Foundation\Support\AdminPrompts;
use App\Modules\Foundation\Support\IdleLimits;
use App\Modules\Foundation\Support\LiveSession;
use App\Modules\Foundation\Support\NamedMedicalLeads;
use App\Modules\Foundation\Support\OwnLogin;
use App\Modules\Foundation\Support\PartnerDisplayNames;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Foundation\Support\RoleScopeTargets;
use App\Modules\Foundation\Support\StaffDisplayNames;
use App\Modules\Foundation\Watch\Probes;
use Carbon\CarbonInterface;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

/**
 * M01 Foundation (plan-WP-07 decision 2): sign-in security, roles and permissions. Loads the module's web and API
 * route files, answers catalogue permissions through the Gate, and refuses to boot without the PIN pepper.
 */
final class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MomentOfTheSource::class, QuietMoment::class);
        // Decision 34, R21: the real permission sets replace Core's fail-closed NoPermissions (one instance per request).
        $this->app->scoped(PermissionSet::class);
        $this->app->scoped(PermissionLookup::class, fn ($app): PermissionSet => $app->make(PermissionSet::class));
        // Decision 8, R27: the code sender (log only on a developer PC in sample mode, else unavailable).
        SmsBinding::register($this->app);
        // Decision 27: the idle limits behind the shared `sessionTimeout` prop and the IdleTimeout middleware.
        $this->app->scoped(SessionTimeouts::class, IdleLimits::class);
        // plan-WP-08 decision 37: a send in the name of an account whose session has ended meanwhile writes nothing.
        $this->app->bind(StillSignedIn::class, LiveSession::class);
        // plan-WP-09 step 4, lead change L-1: the shared step-up prompt and auth problem of the admin pages.
        $this->app->scoped(AdminSurfacePrompts::class, AdminPrompts::class);
        // WP-09 group A: the role targets of a setting override (plan-WP-09 decision 6).
        $this->app->singleton(RoleScopeTargets::class);
        $this->app->tag([RoleScopeTargets::class], ScopeTargets::TAG);
        // WP-09 group B: the real medical-lead reader over Core's fail-closed default (decisions 15, 35), and the
        // staff and partner names of the base's display-name contract (decision 49).
        $this->app->singleton(NamedClinicians::class, NamedMedicalLeads::class);
        $this->app->singleton(StaffDisplayNames::class);
        $this->app->singleton(PartnerDisplayNames::class);
        $this->app->tag([StaffDisplayNames::class, PartnerDisplayNames::class], DisplayNamesForKind::TAG);
        $this->app->tag([StaffDataSection::class], PersonDataRegistry::USER_SECTIONS);
        // plan-WP-25 decision 7: what goes after its days or years.
        $this->app->tag([OldDevices::class, OldBackupRuns::class, OldServiceChecks::class, OldFraudSignals::class, FormerLogins::class], RetentionRule::TAG);
        // plan-WP-25 decision 21: what the night looks for. Perks adds its own.
        $this->app->tag([ManyAccountsOnOneDevice::class], FraudRule::TAG);
        $this->app->tag([MarkedDevices::class], DeviceLogins::TAG);
        // plan-WP-26 part 26g: what the watch looks at, the database first.
        $this->app->bind(Probes::class, function (Application $app): Probes {
            /** @var list<class-string<HealthCheck>> $classes */
            $classes = array_values(array_diff([...config()->array('health.checks'), ...config()->array('health.watch.more')], config()->array('health.watch.not')));

            return new Probes(array_map(fn (string $class): HealthCheck => $app->make($class), $classes));
        });
    }

    public function boot(): void
    {
        $this->requirePinPepper();
        // Decision 29: the 14 named limiters of spec/03 8.3, read from rate_limits.* per request.
        RateLimits::register();
        $this->answerCataloguePermissions();
        OwnLogin::define();
        $this->flushPermissionSetsOnRoleChanges();
        // Decision 28 (N4): the token model that checks a token text before it asks the table.
        Sanctum::usePersonalAccessTokenModel(AccessToken::class);
        $this->registerSessionMiddleware();
        $this->renderRefusedTokens();
        $this->loadRoutes();
        if ($this->app->runningInConsole()) {
            $this->commands([AdminBack::class, AdminFirst::class, BackupBegin::class, BackupEnd::class, BackupFiles::class, RestoreCheckCommand::class, RestoreDoorCommand::class, RestoreReplay::class, WatchServices::class]);
        }
    }

    /**
     * Decision 11: every PIN hash is keyed by PIN_PEPPER_KEY. Without it no PIN could be set or checked, so the app
     * does not start at all (fail closed), except under phpunit, whose throwaway value lives in phpunit.xml.
     */
    private function requirePinPepper(): void
    {
        if ($this->app->environment('testing')) {
            return;
        }

        $pepper = config('hashing.pin_pepper_key');
        if (! is_string($pepper) || strlen($pepper) < 32) {
            throw new RuntimeException('PIN_PEPPER_KEY is missing or shorter than 32 characters: run pwsh scripts/setup-local.ps1 (local) or set it in the server environment.');
        }
    }

    /**
     * R21: a catalogue key (any key of database/data/permission-matrix.php) is answered by the user's permission set;
     * any other ability (policy names, abilities of later WPs) gets null, so the policies decide and an empty database
     * or an artisan boot touches no table.
     */
    private function answerCataloguePermissions(): void
    {
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! $user instanceof User || ! PermissionSet::isCatalogueKey($ability)) {
                return null;
            }

            return in_array($ability, $this->app->make(PermissionLookup::class)->permissionsFor($user), true);
        });
    }

    /** Decision 34: any role, permission or role assignment saved or deleted through its model moves the cache version. */
    private function flushPermissionSetsOnRoleChanges(): void
    {
        $flush = function (): void {
            $this->app->make(PermissionSet::class)->flush();
        };
        foreach ([Role::class, Permission::class, UserRole::class] as $model) {
            $model::saved($flush);
            $model::deleted($flush);
        }
    }

    /** The module's own route files (decision 2): web routes in the web group, API routes under /api/v1. */
    private function loadRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }

    /**
     * Group C's middleware (plan-WP-07 decisions 22, 24, 27, 28, R20) and the token's previous use: Sanctum fires
     * TokenAuthenticated before it writes the new `last_used_at`, so the idle check sees the time of the use before.
     */
    private function registerSessionMiddleware(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('device-session', EnsureDeviceSessionActive::class);
        $router->aliasMiddleware('surface', EnsureSurface::class);
        $router->aliasMiddleware('guest-surface', GuestSurface::class);
        $router->aliasMiddleware('idle', IdleTimeout::class);
        $router->aliasMiddleware('token-fresh', EnsureTokenFresh::class);
        $router->aliasMiddleware('auth-page', NoStore::class);
        $router->aliasMiddleware('landing', Landing::class);

        Event::listen(function (TokenAuthenticated $event): void {
            // A never-used token is measured from its creation (finding 5); neither readable leaves null (refused).
            $used = $event->token->getAttribute('last_used_at') ?? $event->token->getAttribute('created_at');
            $this->app->make('request')->attributes->set(EnsureTokenFresh::PREVIOUS_USE, $used instanceof CarbonInterface ? $used->getTimestamp() : null);
        });
    }

    /**
     * Decision 28, R2: on the API a refused bearer token answers problem+json, not Laravel's bare message. Sanctum
     * refuses an expired token itself (`expires_at`, from `sessions.mobile_max_days`): 401 `token_expired`; a token
     * that no longer exists (deleted by a revoke, a sign-out, a lock) or none: 401 `token_revoked`.
     */
    private function renderRefusedTokens(): void
    {
        /** @var mixed $handler the bound handler (a dev tool may wrap it; then nothing is registered) */
        $handler = $this->app->make(ExceptionHandler::class);
        if (! $handler instanceof Handler) {
            return;
        }
        $handler->renderable(function (AuthenticationException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }
            $bearer = $request->bearerToken();
            $token = is_string($bearer) ? AccessToken::findToken($bearer) : null;
            $expires = $token?->getAttribute('expires_at');
            $code = $expires instanceof CarbonInterface && ! $expires->isFuture() ? 'token_expired' : 'token_revoked';

            return ProblemDetails::response($request, 401, $code, (string) __("auth_errors.{$code}"));
        });
    }
}
