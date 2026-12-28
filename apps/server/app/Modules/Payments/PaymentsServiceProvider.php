<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Settings\Contracts\SecondPerson;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\MoneyNeedsYou;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Listeners\LetGoOfEndedBooking;
use App\Modules\Payments\Listeners\SettleDebtOfCancelledBooking;
use App\Modules\Payments\Listeners\TellAboutMoney;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Policies\DoctorFeeOfferPolicy;
use App\Modules\Payments\Support\DatabaseFeeLookup;
use App\Modules\Payments\Support\OwnBookingMoney;
use App\Modules\Payments\Support\SettingSecondPerson;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The Payments module's provider (plan-WP-11 piece 1K-b, group C).
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        OwnMoney::class => OwnBookingMoney::class,
        FeeLookup::class => DatabaseFeeLookup::class,
        SecondPerson::class => SettingSecondPerson::class,
    ];

    public function boot(): void
    {
        Gate::policy(DoctorFeeOffer::class, DoctorFeeOfferPolicy::class);
        Event::listen(BookingCancelled::class, SettleDebtOfCancelledBooking::class);
        Event::listen(UnpaidBookingEnded::class, LetGoOfEndedBooking::class);
        Event::listen(CheckoutPaid::class, [TellAboutMoney::class, 'paid']);
        Event::listen(MoneyNeedsYou::class, [TellAboutMoney::class, 'held']);
        Event::listen(RefundDecided::class, [TellAboutMoney::class, 'decided']);
        Event::listen(RefundDone::class, [TellAboutMoney::class, 'done']);
    }
}
