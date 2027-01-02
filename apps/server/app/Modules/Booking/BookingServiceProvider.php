<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Directory\DoctorNow;
use App\Core\Files\Events\FileScanned;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Reports\Number;
use App\Core\Ui\HomePart;
use App\Modules\Booking\Console\QueueCloseCommand;
use App\Modules\Booking\Contracts\AlertDoor;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\ReviewDoor;
use App\Modules\Booking\Contracts\VisitBrief;
use App\Modules\Booking\DataRights\BookingRecord;
use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\DataRights\BookingUses;
use App\Modules\Booking\DataRights\LiveBookingBlocker;
use App\Modules\Booking\DataRights\LiveBookingRemoval;
use App\Modules\Booking\Defaults\NoAlerts;
use App\Modules\Booking\Defaults\NoCall;
use App\Modules\Booking\Defaults\NoReview;
use App\Modules\Booking\Defaults\NoVisitBrief;
use App\Modules\Booking\Defaults\PresenceUnknown;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Http\Support\BookingHome;
use App\Modules\Booking\Http\Support\HelpWithARefusal;
use App\Modules\Booking\Listeners\EndHelpWithConsult;
use App\Modules\Booking\Listeners\LookAtTheLine;
use App\Modules\Booking\Listeners\LookForClash;
use App\Modules\Booking\Listeners\TellTheBoards;
use App\Modules\Booking\Listeners\VoiceNoteIsClean;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Numbers\AlertCallsNotHeld;
use App\Modules\Booking\Numbers\BookingsCancelled;
use App\Modules\Booking\Numbers\BookingsComing;
use App\Modules\Booking\Numbers\NoShows;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Retention\OldAssistSessions;
use App\Modules\Booking\Support\AssistNotices;
use App\Modules\Booking\Support\AssistStillSays;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingEnds;
use App\Modules\Booking\Support\BookingMoney;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\BookingStillSays;
use App\Modules\Booking\Support\BookingStillShown;
use App\Modules\Booking\Support\DoctorNowOffer;
use App\Modules\Booking\Support\PassDesk;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\ConsultEnds;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\RefundDoor;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Prescriptions\Events\ConsultClosed;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Booking module: its route files (one per group of WP-12), its Policy and the door a later package takes over. */
final class BookingServiceProvider extends ServiceProvider
{
    private const array WEB = ['web-book.php', 'web-bookings.php', 'web-referrals.php', 'web-queue.php', 'console.php', 'console-duty.php', 'admin.php', 'web-assist.php', 'hw.php'];

    private const array API = ['api.php', 'api-referrals.php', 'api-queue.php', 'api-duty.php'];

    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(BookingHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag([BookingsComing::class, NoShows::class, BookingsCancelled::class, AlertCallsNotHeld::class], Number::TAG);

        // WP-16 binds its own; `If`, so the order of the providers does not matter. PaymentDoor and OwnMoney are bound by Payments.
        $this->app->bindIf(CallPresence::class, PresenceUnknown::class);
        // The AI module binds its own (plan-WP-20).
        $this->app->bindIf(VisitBrief::class, NoVisitBrief::class);
        $this->app->bindIf(CallDoor::class, NoCall::class);
        $this->app->bindIf(ReviewDoor::class, NoReview::class);
        $this->app->bindIf(AlertDoor::class, NoAlerts::class);
        // plan-WP-15 decisions 9 and 13: asked again when a message about a booking leaves.
        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask, Application $app): void {
            $ask->about('booking', fn (): StillTrue => $app->make(BookingStillSays::class));
            $ask->shownTo('booking', fn (): MayStillHear => new BookingStillShown($app->make(BookingAccess::class)));
            $ask->about(AssistNotices::LINK, fn (): StillTrue => $app->make(AssistStillSays::class));
            $ask->shownTo(AssistNotices::LINK, fn (): MayStillHear => $app->make(AssistStillSays::class));
        });
        // plan-WP-19 decision 17: the passes, for the money. What they cost is asked of Payments (PassMoney).
        $this->app->bind(PassDeals::class, PassDesk::class);
        // The website and the menu ask whether "a doctor now" is sold.
        $this->app->bind(DoctorNow::class, DoctorNowOffer::class);
        // What the Payments module asks a booking (plan-WP-13, "Interfaces").
        $this->app->bind(BookingDebts::class, BookingMoney::class);
        $this->app->bind(RefundDoor::class, BookingMoney::class);
        $this->app->bind(ConsultEnds::class, BookingEnds::class);
        $this->app->tag(BookingPurpose::class, CheckoutPurpose::TAG);
        $this->app->tag(BookingSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag([BookingUses::class], UsesHealthRecord::TAG);
        $this->app->tag([OldAssistSessions::class], RetentionRule::TAG);
        $this->app->tag([BookingRecord::class], HealthRecordPart::TAG);
        $this->app->tag(LiveBookingBlocker::class, PersonDataRegistry::BLOCKERS);
        $this->app->tag(LiveBookingRemoval::class, PersonDataRegistry::REMOVAL_CHECKS);
    }

    public function boot(): void
    {
        Gate::policy(Booking::class, BookingPolicy::class);
        Event::listen(RequestHandled::class, HelpWithARefusal::class);
        Event::listen(DoctorScheduleClashFound::class, LookForClash::class);
        Event::listen(DutyStatusChanged::class, LookAtTheLine::class);
        Event::listen(ConsultClosed::class, EndHelpWithConsult::class);
        Event::listen(FileScanned::class, VoiceNoteIsClean::class);
        Event::listen([DutyStatusChanged::class, QueueMoved::class, OfferChanged::class], TellTheBoards::class);

        if ($this->app->runningInConsole()) {
            $this->commands([QueueCloseCommand::class]);
        }

        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (self::WEB as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        foreach (self::API as $file) {
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/'.$file);
        }
        if ($this->app->environment(GatewayBinding::PRACTICE_ENVIRONMENTS)) {
            Route::middleware('web')->group(__DIR__.'/routes/console-duty-practice.php');
        }
    }
}
