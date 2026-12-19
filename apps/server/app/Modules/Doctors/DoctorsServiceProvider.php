<?php

declare(strict_types=1);

namespace App\Modules\Doctors;

use Illuminate\Support\ServiceProvider;

/**
 * The Doctors module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group A (settings): DoctorScopeTargets, tagged ScopeTargets::TAG (plan-WP-09 decision 6). WP-11 later adds its routes, policies and doctor directory binding (plan-WP-11 item 9.5).
 */
final class DoctorsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }
}
