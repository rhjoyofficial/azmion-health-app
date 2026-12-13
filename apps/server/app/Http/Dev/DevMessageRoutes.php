<?php

declare(strict_types=1);

namespace App\Http\Dev;

use App\Core\Sample\SampleMode;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * The developer message log `/dev/messages` (AD-61, plan-WP-07 decision 8, R22). Four independent locks: APP_ENV
 * local AND APP_DEBUG AND DEV_MESSAGES (config app.dev_messages, default off) AND `system.sample_mode` on. The three
 * config locks decide whether the route exists at all (read at boot, no database); all four are read again at
 * request time by the route guard (EnsureDevMessagesOpen) and by the controller, so a cached route list or a sample
 * mode switched off never serves it. Separate from WP-06's DevRoutes (the UI kit gallery has its own flag).
 */
final class DevMessageRoutes
{
    public static function enabled(): bool
    {
        if (! self::configOpen()) {
            return false;
        }

        try {
            return app(SampleMode::class)->isOn();
        } catch (Throwable) {
            return false;
        }
    }

    public static function registerIfEnabled(): void
    {
        if (! self::configOpen()) {
            return;
        }

        Route::middleware('web')
            ->prefix('dev')
            ->name('dev.')
            ->group(base_path('routes/dev-messages.php'));
    }

    private static function configOpen(): bool
    {
        return app()->environment('local')
            && config()->boolean('app.debug')
            && config()->boolean('app.dev_messages');
    }
}
