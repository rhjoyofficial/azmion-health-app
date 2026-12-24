<?php

declare(strict_types=1);

namespace App\Modules\Vault;

use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Modules\Vault\RuleData\CriticalValueEntries;
use App\Modules\Vault\Settings\ShareCustomMaxCoversPresets;
use App\Modules\Vault\Settings\UploadTargetReadable;
use Illuminate\Support\ServiceProvider;

/** The Vault module (M07): the danger list's entry handler of WP-09, and the vault of WP-18. */
final class VaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CriticalValueEntries::class);
        $this->app->tag([CriticalValueEntries::class], RuleSetService::ENTRY_HANDLERS);

        $this->app->tag([ShareCustomMaxCoversPresets::class, UploadTargetReadable::class], SettingsService::CROSS_CHECKS);
    }
}
