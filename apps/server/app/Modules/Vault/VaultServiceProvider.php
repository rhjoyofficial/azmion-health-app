<?php

declare(strict_types=1);

namespace App\Modules\Vault;

use App\Core\DataRights\PersonDataRegistry;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ShareableDoctors;
use App\Modules\Vault\DataRights\VaultSection;
use App\Modules\Vault\Defaults\NoPartnerOrders;
use App\Modules\Vault\Defaults\TableDoctorDirectory;
use App\Modules\Vault\Listeners\EndSharesOfHiddenItem;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use App\Modules\Vault\RuleData\CriticalValueEntries;
use App\Modules\Vault\Settings\ShareCustomMaxCoversPresets;
use App\Modules\Vault\Settings\UploadTargetReadable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Vault module (M07): the danger list's entry handler of WP-09, and the vault of WP-18. */
final class VaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CriticalValueEntries::class);
        $this->app->tag([CriticalValueEntries::class], RuleSetService::ENTRY_HANDLERS);

        $this->app->tag([ShareCustomMaxCoversPresets::class, UploadTargetReadable::class], SettingsService::CROSS_CHECKS);

        $this->app->tag([VaultSection::class], PersonDataRegistry::SECTIONS);

        // bindIf: the module that owns the doctors binds its own answer, whichever provider comes first.
        $this->app->bindIf(ShareableDoctors::class, TableDoctorDirectory::class);
        $this->app->bindIf(PartnerOrderRight::class, NoPartnerOrders::class);
    }

    public function boot(): void
    {
        Gate::policy(VaultItem::class, VaultItemPolicy::class);
        Event::listen(ItemHidden::class, EndSharesOfHiddenItem::class);

        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('web')->group(__DIR__.'/routes/web-reports.php');
        foreach (['items', 'shares'] as $group) {
            Route::middleware('web')->group(__DIR__."/routes/web-{$group}.php");
            Route::middleware('api')->prefix('api/v1')->group(__DIR__."/routes/api-{$group}.php");
        }
    }
}
