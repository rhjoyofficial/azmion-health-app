<?php

declare(strict_types=1);

namespace App\Modules\Vault;

use App\Core\RuleSets\RuleSetService;
use App\Modules\Vault\RuleData\CriticalValueEntries;
use Illuminate\Support\ServiceProvider;

/**
 * The Vault module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group C (rules): the critical_values entry handler, tagged
 * RuleSetService::ENTRY_HANDLERS (plan-WP-09 decision 19).
 */
final class VaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CriticalValueEntries::class);
        $this->app->tag([CriticalValueEntries::class], RuleSetService::ENTRY_HANDLERS);
    }
}
