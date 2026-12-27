<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\DataRights\LiveBookingBlocker;
use App\Modules\Booking\DataRights\LiveBookingRemoval;
use App\Modules\Booking\Defaults\PracticePayments;
use App\Modules\Booking\Defaults\PresenceUnknown;
use App\Modules\Booking\Http\Support\HelpWithARefusal;
use App\Modules\Booking\Listeners\LookForClash;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingMoney;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\RefundDoor;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Booking module: its route files (one per group of WP-12), its Policy and the two doors a later package takes over. */
final class BookingServiceProvider extends ServiceProvider
{
    private const array WEB = ['web-book.php', 'web-bookings.php', 'console.php', 'admin.php'];

    public function register(): void
    {
        // WP-13 and WP-16 bind their own; `If`, so the order of the providers does not matter.
        $this->app->bindIf(PaymentDoor::class, PracticePayments::class);
        $this->app->bindIf(CallPresence::class, PresenceUnknown::class);
        // What the Payments module asks a booking (plan-WP-13, "Interfaces").
        $this->app->bind(BookingDebts::class, BookingMoney::class);
        $this->app->bind(RefundDoor::class, BookingMoney::class);
        $this->app->tag(BookingPurpose::class, CheckoutPurpose::TAG);
        $this->app->tag(BookingSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag(LiveBookingBlocker::class, PersonDataRegistry::BLOCKERS);
        $this->app->tag(LiveBookingRemoval::class, PersonDataRegistry::REMOVAL_CHECKS);
    }

    public function boot(): void
    {
        Gate::policy(Booking::class, BookingPolicy::class);
        Event::listen(RequestHandled::class, HelpWithARefusal::class);
        Event::listen(DoctorScheduleClashFound::class, LookForClash::class);

        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (self::WEB as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }
}
