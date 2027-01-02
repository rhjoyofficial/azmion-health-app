<?php

declare(strict_types=1);

namespace App\Modules\Services;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PartnerShares;
use App\Modules\Payments\Contracts\SaleDebts;
use App\Modules\Prescriptions\Events\PrescriptionCancelled;
use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Services\DataRights\LiveOrderBlocker;
use App\Modules\Services\DataRights\LiveOrderRemoval;
use App\Modules\Services\DataRights\OrdersSection;
use App\Modules\Services\DataRights\OrderUses;
use App\Modules\Services\DataRights\PartnerUsersSection;
use App\Modules\Services\Listeners\HearOfEndedPaper;
use App\Modules\Services\Retention\OldPartnerPlaces;
use App\Modules\Services\Settings\AnswerHoursInOrder;
use App\Modules\Services\Settings\ReportsWaitForAlarms;
use App\Modules\Services\Settings\VisitWindows;
use App\Modules\Services\Support\LabReportRight;
use App\Modules\Services\Support\NoticedOrders;
use App\Modules\Services\Support\OrderDebts;
use App\Modules\Services\Support\OrderNotices;
use App\Modules\Services\Support\OrderPurpose;
use App\Modules\Services\Support\OrdersDesk;
use App\Modules\Services\Support\OrdersHome;
use App\Modules\Services\Support\OrderStillSays;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Services module: orders at partner labs and pharmacies (WP-22). */
final class ServicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(OrdersHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(OrdersDesk::class, DeskWork::TAG);

        // What the Payments module asks an order (plan-WP-22 "Interfaces").
        $this->app->bind(SaleDebts::class, OrderDebts::class);
        $this->app->bind(PartnerShares::class, PartnerBook::class);
        // What the record asks before a lab adds a report.
        $this->app->bind(PartnerOrderRight::class, LabReportRight::class);
        $this->app->tag(OrderPurpose::class, CheckoutPurpose::TAG);
        // What the sender of an SMS asks before it leaves (plan-WP-15 decisions 9 and 13).
        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask, Application $app): void {
            foreach ([OrderNotices::ORDER, OrderNotices::PARTNER_ORDER] as $type) {
                $ask->about($type, fn (): StillTrue => new OrderStillSays);
                $ask->shownTo($type, fn (): MayStillHear => $app->make(NoticedOrders::class));
            }
        });
        $this->app->tag([VisitWindows::class, ReportsWaitForAlarms::class, AnswerHoursInOrder::class], SettingsService::CROSS_CHECKS);
        $this->app->tag(OrdersSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag([OrderUses::class], UsesHealthRecord::TAG);
        $this->app->tag(PartnerUsersSection::class, PersonDataRegistry::USER_SECTIONS);
        $this->app->tag([OldPartnerPlaces::class], RetentionRule::TAG);
        $this->app->tag(LiveOrderBlocker::class, PersonDataRegistry::BLOCKERS);
        $this->app->tag(LiveOrderRemoval::class, PersonDataRegistry::REMOVAL_CHECKS);
    }

    public function boot(): void
    {
        Event::listen([PrescriptionReplaced::class, PrescriptionCancelled::class], HearOfEndedPaper::class);
        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('web')->group(__DIR__.'/routes/admin.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }
}
