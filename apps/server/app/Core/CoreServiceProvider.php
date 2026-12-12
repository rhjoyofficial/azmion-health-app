<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Audit\AuditContext;
use App\Core\Audit\VerifyAuditSeals;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Auth\Defaults\NobodyActsFor;
use App\Core\Auth\Defaults\NoConsultAccess;
use App\Core\Auth\Defaults\NoEmergencyAccess;
use App\Core\Auth\Defaults\NoShares;
use App\Core\Database\PartitionsCommand;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\Checks\SampleModeNeedsPublishedRules;
use App\Core\Settings\Checks\UploadTargetBelowOriginal;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\SystemClock;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the Core kit (WP-02). Each tool adds its own binding below, one block per tool, nothing else.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Time
        $this->app->singleton(Clock::class, SystemClock::class);

        // Audit + access log: one context per request or job (scoped, so a queue worker never reuses the last job's).
        $this->app->scoped(AuditContext::class);

        // Settings + RuleSets: scoped (one per request or job), because each tracks its own uncommitted changes.
        // Modules add their spec/08 section 4 checks with $this->app->tag([...], SettingsService::CROSS_CHECKS).
        $this->app->scoped(SettingsService::class);
        $this->app->scoped(RuleSetService::class);
        $this->app->tag([
            UploadTargetBelowOriginal::class,
            SampleModeNeedsPublishedRules::class,
        ], SettingsService::CROSS_CHECKS);

        // BasePolicy: deny-all answers until WP-08 / WP-12 / WP-16 bind the real resolvers.
        // singletonIf, so a module's binding wins whichever provider registers first.
        $this->app->singletonIf(ActingForResolver::class, NobodyActsFor::class);
        $this->app->singletonIf(ConsultAccessResolver::class, NoConsultAccess::class);
        $this->app->singletonIf(ShareResolver::class, NoShares::class);
        $this->app->singletonIf(EmergencyAccessResolver::class, NoEmergencyAccess::class);
    }

    public function boot(): void
    {
        // Audit + Partitions commands
        if ($this->app->runningInConsole()) {
            $this->commands([VerifyAuditSeals::class, PartitionsCommand::class]);
        }
        //
    }
}
