<?php

declare(strict_types=1);

namespace App\Modules\Education;

use App\Core\Settings\SettingsService;
use App\Core\Ui\WaitingWork;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Policies\HealthVideoPolicy;
use App\Modules\Education\Settings\LowDataBelowStandard;
use App\Modules\Education\Settings\VersionsFitTheFolder;
use App\Modules\Education\Support\VideosThatWait;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M16 Health videos: its two save checks of settings (low data below standard, both versions fit the folder of the film cutter),
 * the rule of one video (HealthVideoPolicy), the pages of doctors, staff and patients, and the public files (plan-WP-10 decision 24a).
 */
final class EducationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([LowDataBelowStandard::class, VersionsFitTheFolder::class], SettingsService::CROSS_CHECKS);
        $this->app->tag([VideosThatWait::class], WaitingWork::TAG);
    }

    public function boot(): void
    {
        Gate::policy(HealthVideo::class, HealthVideoPolicy::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (['console.php', 'admin.php', 'app.php'] as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        Route::group([], __DIR__.'/routes/media.php');
    }
}
