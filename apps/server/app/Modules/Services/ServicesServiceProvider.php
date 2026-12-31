<?php

declare(strict_types=1);

namespace App\Modules\Services;

use App\Core\DataRights\PersonDataRegistry;
use App\Core\Settings\SettingsService;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PartnerShares;
use App\Modules\Payments\Contracts\SaleDebts;
use App\Modules\Services\DataRights\LiveOrderBlocker;
use App\Modules\Services\DataRights\LiveOrderRemoval;
use App\Modules\Services\DataRights\OrdersSection;
use App\Modules\Services\DataRights\PartnerUsersSection;
use App\Modules\Services\Settings\ReportsWaitForAlarms;
use App\Modules\Services\Settings\VisitWindows;
use App\Modules\Services\Support\LabReportRight;
use App\Modules\Services\Support\OrderDebts;
use App\Modules\Services\Support\OrderPurpose;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Services module: orders at partner labs and pharmacies (WP-22). */
final class ServicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // What the Payments module asks an order (plan-WP-22 "Interfaces").
        $this->app->bind(SaleDebts::class, OrderDebts::class);
        $this->app->bind(PartnerShares::class, PartnerBook::class);
        // What the record asks before a lab adds a report.
        $this->app->bind(PartnerOrderRight::class, LabReportRight::class);
        $this->app->tag(OrderPurpose::class, CheckoutPurpose::TAG);
        $this->app->tag([VisitWindows::class, ReportsWaitForAlarms::class], SettingsService::CROSS_CHECKS);
        $this->app->tag(OrdersSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag(PartnerUsersSection::class, PersonDataRegistry::USER_SECTIONS);
        $this->app->tag(LiveOrderBlocker::class, PersonDataRegistry::BLOCKERS);
        $this->app->tag(LiveOrderRemoval::class, PersonDataRegistry::REMOVAL_CHECKS);
    }

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('web')->group(__DIR__.'/routes/admin.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }
}
