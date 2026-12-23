<?php

declare(strict_types=1);

namespace App\Modules\Education;

use App\Core\Settings\SettingsService;
use App\Modules\Education\Settings\LowDataBelowStandard;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M16 Health videos: its spec/08 section 4 save check (check 15, low data below standard) and the public files of its videos
 * (plan-WP-10 decision 24a).
 */
final class EducationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([LowDataBelowStandard::class], SettingsService::CROSS_CHECKS);
    }

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::group([], __DIR__.'/routes/media.php');
    }
}
