<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\Models\SettingDefinition;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Admin\Support\AreaScopeTargets;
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
        // Group D: CachedAreaTree bound to Core's AreaTree (decision 24).

        // Group A: the area targets of a setting override (decision 6).
        $this->app->singleton(AreaScopeTargets::class);
        $this->app->tag([AreaScopeTargets::class], ScopeTargets::TAG);
    }

    public function boot(): void
    {
        // Group A: who sees and edits which setting (decision 7).
        Gate::policy(SettingDefinition::class, SettingDefinitionPolicy::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::group([], __DIR__.'/routes/media.php');
    }
}
