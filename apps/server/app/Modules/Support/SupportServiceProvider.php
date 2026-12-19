<?php

declare(strict_types=1);

namespace App\Modules\Support;

use Illuminate\Support\ServiceProvider;

/**
 * The Support module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group C (rules): the danger_signs, helplines and hospitals entry handlers, tagged RuleSetService::ENTRY_HANDLERS (plan-WP-09 decision 19).
 */
final class SupportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }
}
