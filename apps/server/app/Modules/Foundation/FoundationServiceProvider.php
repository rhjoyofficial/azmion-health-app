<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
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
    public function boot(): void
    {
        $this->requirePinPepper();
        $this->answerCataloguePermissions();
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
     * R21: a catalogue key is answered by the user's permission set; any other ability (policy names, abilities of
     * later WPs) gets null, so the policies decide and an empty database or an artisan boot touches no table.
     */
    private function answerCataloguePermissions(): void
    {
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! $user instanceof User || ! PermissionKeys::has($ability)) {
                return null;
            }

            return in_array($ability, $this->app->make(PermissionLookup::class)->permissionsFor($user), true);
        });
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
