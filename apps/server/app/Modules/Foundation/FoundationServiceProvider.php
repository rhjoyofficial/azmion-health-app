<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsBinding;
use App\Models\User;
use App\Modules\Foundation\Models\Permission;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * M01 Foundation (plan-WP-07 decision 2): sign-in security, roles and permissions. Loads the module's web and API
 * route files, answers catalogue permissions through the Gate, and refuses to boot without the PIN pepper.
 */
final class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Decision 34, R21: the real permission sets replace Core's fail-closed NoPermissions (one instance per request).
        $this->app->scoped(PermissionSet::class);
        $this->app->scoped(PermissionLookup::class, fn ($app): PermissionSet => $app->make(PermissionSet::class));
        // Decision 8, R27: the code sender (log only on a developer PC in sample mode, else unavailable).
        SmsBinding::register($this->app);
    }

    public function boot(): void
    {
        $this->requirePinPepper();
        // Decision 29: the 14 named limiters of spec/03 8.3, read from rate_limits.* per request.
        RateLimits::register();
        $this->answerCataloguePermissions();
        $this->flushPermissionSetsOnRoleChanges();
        $this->loadRoutes();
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
}
