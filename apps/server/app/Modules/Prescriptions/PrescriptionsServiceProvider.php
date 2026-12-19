<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions;

use App\Core\RuleSets\RuleSetService;
use App\Modules\Prescriptions\RuleData\MedicineRuleEntries;
use Illuminate\Support\ServiceProvider;

/**
 * The Prescriptions module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group C (rules): the medicine_rules entry handler, tagged
 * RuleSetService::ENTRY_HANDLERS (plan-WP-09 decision 19).
 */
final class PrescriptionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MedicineRuleEntries::class);
        $this->app->tag([MedicineRuleEntries::class], RuleSetService::ENTRY_HANDLERS);
    }
}
