<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Reports\Number;
use App\Core\Reports\Report;
use App\Core\Settings\Contracts\SecondPerson;
use App\Core\Ui\HomePart;
use App\Core\Ui\WaitingWork;
use App\Modules\Booking\Contracts\HeldMoney;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Doctors\Events\ShiftClosed;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\MoneyFigures;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Contracts\RefundRequestDoor;
use App\Modules\Payments\DataRights\InvoicePapers;
use App\Modules\Payments\DataRights\MoneySection;
use App\Modules\Payments\DataRights\MoneyUnderWayBlocker;
use App\Modules\Payments\DataRights\MoneyUses;
use App\Modules\Payments\DataRights\OpenDueBlocker;
use App\Modules\Payments\DataRights\WalletMoneyBlocker;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\MoneyNeedsYou;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Http\Support\MoneyDesk;
use App\Modules\Payments\Listeners\LetGoOfEndedBooking;
use App\Modules\Payments\Listeners\MakePapers;
use App\Modules\Payments\Listeners\PayClosedShift;
use App\Modules\Payments\Listeners\SettleDebtOfCancelledBooking;
use App\Modules\Payments\Listeners\SettleEndedOrder;
use App\Modules\Payments\Listeners\StopPayoutsAfterRecovery;
use App\Modules\Payments\Listeners\TellAboutMoney;
use App\Modules\Payments\Listeners\TellAboutWithdrawal;
use App\Modules\Payments\Listeners\WatchRepeatedRefunds;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Numbers\MoneyNumber;
use App\Modules\Payments\Policies\DoctorFeeOfferPolicy;
use App\Modules\Payments\Reports\DoctorsReport;
use App\Modules\Payments\Reports\MoneyReport;
use App\Modules\Payments\Reports\PayoutsReport;
use App\Modules\Payments\Reports\RefundsReport;
use App\Modules\Payments\Support\AskForPayerDoor;
use App\Modules\Payments\Support\BasketStillSays;
use App\Modules\Payments\Support\BookingMoneyBack;
use App\Modules\Payments\Support\DatabaseFeeLookup;
use App\Modules\Payments\Support\DuesHome;
use App\Modules\Payments\Support\FeeDifferencePurpose;
use App\Modules\Payments\Support\GatewayDoor;
use App\Modules\Payments\Support\HeldMoneyWaits;
use App\Modules\Payments\Support\MoneyBeingChecked;
use App\Modules\Payments\Support\NoDiscounts;
use App\Modules\Payments\Support\NoEarningHolds;
use App\Modules\Payments\Support\NothingEarned;
use App\Modules\Payments\Support\OwnBookingMoney;
use App\Modules\Payments\Support\PassMoneyDesk;
use App\Modules\Payments\Support\PayoutsUnderWay;
use App\Modules\Payments\Support\SettingSecondPerson;
use App\Modules\Services\Events\OrderEnded;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The Payments module's provider (plan-WP-11 piece 1K-b, group C).
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        OwnMoney::class => OwnBookingMoney::class,
        MoneyBack::class => BookingMoneyBack::class,
        HeldMoney::class => MoneyBeingChecked::class,
        PaymentDoor::class => GatewayDoor::class,
        RefundRequestDoor::class => AskForPayerDoor::class,
        FeeLookup::class => DatabaseFeeLookup::class,
        SecondPerson::class => SettingSecondPerson::class,
    ];

    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(DuesHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(MoneyDesk::class, DeskWork::TAG);
        foreach (array_keys(MoneyNumber::KINDS) as $kind) {
            $this->app->bind("payments.number.{$kind}", static fn (Application $app): MoneyNumber => new MoneyNumber($app->make(MoneyFigures::class), $kind));
            $this->app->tag("payments.number.{$kind}", Number::TAG);
        }

        foreach (['payments.report.doctors' => true, 'payments.report.doctors_work' => false] as $name => $withMoney) {
            $this->app->bind($name, static fn (Application $app): DoctorsReport => $app->make(DoctorsReport::class, ['withMoney' => $withMoney]));
        }
        $this->app->tag([MoneyReport::class, RefundsReport::class, PayoutsReport::class, 'payments.report.doctors', 'payments.report.doctors_work'], Report::TAG);

        $this->app->tag(MoneySection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag(InvoicePapers::class, PersonDataRegistry::PAPERS);
        $this->app->tag([MoneyUses::class], UsesHealthRecord::TAG);
        $this->app->tag(HeldMoneyWaits::class, WaitingWork::TAG);
        $this->app->tag(FeeDifferencePurpose::class, CheckoutPurpose::TAG);
        $this->app->bind(PassMoney::class, PassMoneyDesk::class);
        // The module of the perks binds the real one.
        $this->app->bindIf(Discounts::class, NoDiscounts::class);
        $this->app->bindIf(ConsultFinal::class, NothingEarned::class);
        // The Support module binds its own answer: an open complaint holds the share (plan-WP-13 decision 37).
        $this->app->bindIf(EarningHolds::class, NoEarningHolds::class);
        $this->app->bind(DoctorPayouts::class, PayoutsUnderWay::class);
        // plan-WP-15 decision 13. Who may hear it: only the login that paid (Support\Messages\LoginThatPaid).
        $this->app->afterResolving(AskAgain::class, fn (AskAgain $ask) => $ask->about('checkout', fn (): StillTrue => new BasketStillSays));
        $this->app->tag([WalletMoneyBlocker::class, OpenDueBlocker::class, MoneyUnderWayBlocker::class], PersonDataRegistry::BLOCKERS);
    }

    public function boot(): void
    {
        Gate::policy(DoctorFeeOffer::class, DoctorFeeOfferPolicy::class);
        Event::listen(BookingCancelled::class, SettleDebtOfCancelledBooking::class);
        Event::listen(UnpaidBookingEnded::class, LetGoOfEndedBooking::class);
        Event::listen(OrderEnded::class, SettleEndedOrder::class);
        Event::listen(CheckoutPaid::class, [TellAboutMoney::class, 'paid']);
        Event::listen(MoneyNeedsYou::class, [TellAboutMoney::class, 'held']);
        Event::listen(RefundDecided::class, [TellAboutMoney::class, 'decided']);
        Event::listen(RefundDone::class, [TellAboutMoney::class, 'done']);
        Event::listen(CheckoutPaid::class, [MakePapers::class, 'paid']);
        Event::listen(RefundDecided::class, [MakePapers::class, 'decided']);
        Event::listen(RefundDecided::class, [WatchRepeatedRefunds::class, 'handle']);
        Event::listen(ShiftClosed::class, PayClosedShift::class);
        Event::listen(DoctorPhoneChanged::class, StopPayoutsAfterRecovery::class);
        Event::listen(WithdrawalMoved::class, TellAboutWithdrawal::class);

        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('web')->group(__DIR__.'/routes/web-pay.php');
        Route::middleware('web')->group(__DIR__.'/routes/web-wallet.php');
        Route::middleware('web')->group(__DIR__.'/routes/hw-pay.php');
        Route::middleware('web')->group(__DIR__.'/routes/admin-money.php');
        Route::group([], __DIR__.'/routes/console-earnings.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
        // Outside of `web`: no session and no form token.
        Route::group([], __DIR__.'/routes/webhooks.php');
        if ($this->app->environment(GatewayBinding::PRACTICE_ENVIRONMENTS)) {
            Route::middleware('web')->group(__DIR__.'/routes/practice.php');
        }
    }
}
