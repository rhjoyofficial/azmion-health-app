<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Areas\AreaTree;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Desk\DeskWork;
use App\Core\Incidents\ComplaintBecameIncident;
use App\Core\Incidents\IncidentChoices;
use App\Core\Settings\Checks\BrandLogoFile;
use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsService;
use App\Core\Ui\StaffHome;
use App\Modules\Admin\Console\MakeCmsImageVariants;
use App\Modules\Admin\DataRights\IncidentsSection;
use App\Modules\Admin\Listeners\MakeIncidentOfComplaint;
use App\Modules\Admin\Metrics\ReadStaffHome;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Admin\Retention\OldIncidents;
use App\Modules\Admin\Support\AdminDesk;
use App\Modules\Admin\Support\AreaScopeTargets;
use App\Modules\Admin\Support\CachedAreaTree;
use App\Modules\Admin\Support\CasesOfRecordings;
use App\Modules\Admin\Support\ChoicesOfIncidents;
use App\Modules\Calls\Contracts\RecordingBasis;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M11 Admin (plan-WP-09): settings, rule data, coverage areas, brand and website content on the admin surface. The
 * lead wrote this provider in step 1; the wave-1 and wave-2 groups add their bindings to register() in their own
 * blocks. Route files have one owner each (plan-WP-09 step 1): routes/web.php (lead) loads settings.php (group A),
 * rules.php (group C) and content.php (group D) in the web group; routes/media.php (group D) holds the public picture
 * routes OUTSIDE the web group (no session, no cookie; decision 28).
 */
final class AdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(AdminDesk::class, DeskWork::TAG);
        $this->app->bind(StaffHome::class, ReadStaffHome::class);

        // Group D: CachedAreaTree bound to Core's AreaTree (decision 24): one instance, so the writers and the readers
        // of a process share its pending count. The single-key check of brand.logo_file (decision 25).
        $this->app->singleton(CachedAreaTree::class);
        $this->app->singleton(AreaTree::class, fn ($app): CachedAreaTree => $app->make(CachedAreaTree::class));
        $this->app->tag([BrandLogoFile::class], SettingsService::CROSS_CHECKS);

        // Group A: the area targets of a setting override (decision 6).
        $this->app->singleton(AreaScopeTargets::class);
        $this->app->tag([AreaScopeTargets::class], ScopeTargets::TAG);

        // plan-WP-16 decision 33: behind which case staff may open a recording.
        $this->app->bind(RecordingBasis::class, CasesOfRecordings::class);
        $this->app->tag([IncidentsSection::class], PersonDataRegistry::SECTIONS);
        $this->app->tag([OldIncidents::class], RetentionRule::TAG);
        $this->app->bind(IncidentChoices::class, ChoicesOfIncidents::class);
    }

    public function boot(): void
    {
        // plan-WP-24 decision 15: a complaint that is handed over.
        Event::listen(ComplaintBecameIncident::class, MakeIncidentOfComplaint::class);

        // Group A: who sees and edits which setting (decision 7).
        Gate::policy(SettingDefinition::class, SettingDefinitionPolicy::class);

        // Group D of WP-10: the small copies of website pictures (decision 31).
        if ($this->app->runningInConsole()) {
            $this->commands([MakeCmsImageVariants::class]);
        }

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::group([], __DIR__.'/routes/media.php');
    }
}
