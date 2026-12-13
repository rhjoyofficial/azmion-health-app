<?php

declare(strict_types=1);

namespace App\Http\Dev;

use Illuminate\Support\Facades\Route;

/**
 * Dev-only routes (plan-WP-06 decision 29, R10). Three independent locks: APP_ENV=local AND
 * APP_DEBUG AND DEV_UI_KIT (config app.dev_ui_kit, default off). The controller checks again on
 * every request, so a cached route list can never serve the gallery outside a developer PC.
 */
final class DevRoutes
{
    public static function enabled(): bool
    {
        return app()->environment('local')
            && config()->boolean('app.debug')
            && config()->boolean('app.dev_ui_kit');
    }

    public static function registerIfEnabled(): void
    {
        if (! self::enabled()) {
            return;
        }

        Route::middleware('web')
            ->prefix('dev')
            ->name('dev.')
            ->group(base_path('routes/dev.php'));
    }
}
