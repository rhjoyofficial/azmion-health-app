<?php

declare(strict_types=1);

namespace App\Modules\Vault;

use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\NamedFiles;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Core\Ui\WaitingWork;
use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Booking\Contracts\AlertDoor;
use App\Modules\Vault\Console\EscalateAlertsCommand;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ShareableDoctors;
use App\Modules\Vault\DataRights\OpenAlertBlocker;
use App\Modules\Vault\DataRights\VaultRecord;
use App\Modules\Vault\DataRights\VaultSection;
use App\Modules\Vault\DataRights\VaultUses;
use App\Modules\Vault\Defaults\NoPartnerOrders;
use App\Modules\Vault\Defaults\TableDoctorDirectory;
use App\Modules\Vault\Listeners\EndSharesOfHiddenItem;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use App\Modules\Vault\RuleData\CriticalValueEntries;
use App\Modules\Vault\Settings\FoldWithinAcknowledge;
use App\Modules\Vault\Settings\ShareCustomMaxCoversPresets;
use App\Modules\Vault\Settings\UploadTargetReadable;
use App\Modules\Vault\Settings\ValuesOpenNeedsSms;
use App\Modules\Vault\Support\AlertReceivers;
use App\Modules\Vault\Support\AlertsWaiting;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\VaultHome;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Vault module (M07): the danger list's entry handler of WP-09, and the vault of WP-18. */
final class VaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(VaultHome::class, HomePart::TAG);
        $this->app->singleton(CriticalValueEntries::class);
        $this->app->tag([CriticalValueEntries::class], RuleSetService::ENTRY_HANDLERS);

        $this->app->tag([ShareCustomMaxCoversPresets::class, UploadTargetReadable::class, FoldWithinAcknowledge::class, ValuesOpenNeedsSms::class], SettingsService::CROSS_CHECKS);

        $this->app->tag([VaultSection::class], PersonDataRegistry::SECTIONS);
        $this->app->tag([VaultUses::class], UsesHealthRecord::TAG);
        $this->app->tag([VaultRecord::class], HealthRecordPart::TAG);
        $this->app->bind(NamedFiles::class, FilesPointedAt::class);
        $this->app->tag([OpenAlertBlocker::class], PersonDataRegistry::BLOCKERS);
        $this->app->tag(AlertsWaiting::class, WaitingWork::TAG);

        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask, Application $app): void {
            $ask->circle(Circle::Critical, fn (): MayStillHear => $app->make(AlertReceivers::class));
            $ask->about('critical_alert', fn (): StillTrue => $app->make(AlertReceivers::class));
        });

        $this->app->bind(AlertDoor::class, AlertReceivers::class);

        // bindIf: the module that owns the doctors binds its own answer, whichever provider comes first.
        $this->app->bindIf(ShareableDoctors::class, TableDoctorDirectory::class);
        $this->app->bindIf(PartnerOrderRight::class, NoPartnerOrders::class);
    }

    public function boot(): void
    {
        Gate::policy(VaultItem::class, VaultItemPolicy::class);
        Event::listen(ItemHidden::class, EndSharesOfHiddenItem::class);
        $this->commands([EscalateAlertsCommand::class]);

        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('web')->group(__DIR__.'/routes/web-reports.php');
        foreach (['items', 'shares', 'values', 'alerts'] as $group) {
            Route::middleware('web')->group(__DIR__."/routes/web-{$group}.php");
            Route::middleware('api')->prefix('api/v1')->group(__DIR__."/routes/api-{$group}.php");
        }
    }
}
