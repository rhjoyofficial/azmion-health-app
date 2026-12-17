<?php

declare(strict_types=1);

namespace App\Modules\Education;

use App\Core\Settings\SettingsService;
use App\Modules\Education\Settings\LowDataBelowStandard;
use Illuminate\Support\ServiceProvider;

/** M16 Health videos: adds its spec/08 section 4 save check (check 15, low data below standard) to the settings service. */
final class EducationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([LowDataBelowStandard::class], SettingsService::CROSS_CHECKS);
    }
}
