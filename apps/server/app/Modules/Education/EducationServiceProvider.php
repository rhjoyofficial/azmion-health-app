<?php

declare(strict_types=1);

namespace App\Modules\Education;

use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Desk\DeskWork;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Core\Ui\WaitingWork;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Education\Listeners\TakeOffVideosOfLeftDoctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Policies\HealthVideoPolicy;
use App\Modules\Education\Retention\OldVideoViews;
use App\Modules\Education\Settings\LowDataBelowStandard;
use App\Modules\Education\Settings\VersionsFitTheFolder;
use App\Modules\Education\Support\VideoDataSection;
use App\Modules\Education\Support\VideosDesk;
use App\Modules\Education\Support\VideosHome;
use App\Modules\Education\Support\VideosThatWait;
use Illuminate\Support\Facades\Event;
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
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(VideosHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(VideosDesk::class, DeskWork::TAG);

        $this->app->tag([LowDataBelowStandard::class, VersionsFitTheFolder::class], SettingsService::CROSS_CHECKS);
        $this->app->tag([VideosThatWait::class], WaitingWork::TAG);
        $this->app->tag([VideoDataSection::class], PersonDataRegistry::USER_SECTIONS);
        $this->app->tag([OldVideoViews::class], RetentionRule::TAG);
    }

    public function boot(): void
    {
        Gate::policy(HealthVideo::class, HealthVideoPolicy::class);
        Event::listen(DoctorStatusChanged::class, TakeOffVideosOfLeftDoctor::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (['console.php', 'admin.php', 'app.php'] as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
        Route::group([], __DIR__.'/routes/media.php');
    }
}
