<?php

declare(strict_types=1);

namespace App\Modules\Support;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\CallsInstead;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\ReminderRound;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\FollowUps;
use App\Core\Reports\Number;
use App\Core\Reports\Report;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingChanged;
use App\Core\Ui\HomePart;
use App\Modules\Booking\Contracts\ReviewDoor;
use App\Modules\Calls\Contracts\ComplaintBasis;
use App\Modules\Foundation\Events\AccountFrozenByOwner;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Support\DataRights\OpenComplaintWarning;
use App\Modules\Support\DataRights\SupportSection;
use App\Modules\Support\DataRights\SupportUses;
use App\Modules\Support\Listeners\ForgetAlarmPhones;
use App\Modules\Support\Listeners\OpenTaskForLockedOut;
use App\Modules\Support\Messages\CallAboutBooking;
use App\Modules\Support\Messages\LoginThatPaid;
use App\Modules\Support\Messages\ThreadStillSays;
use App\Modules\Support\Numbers\ComplaintsCame;
use App\Modules\Support\Numbers\Stars;
use App\Modules\Support\Reminders\BookingReminders;
use App\Modules\Support\Reports\ComplaintsReport;
use App\Modules\Support\RuleData\DangerSignEntries;
use App\Modules\Support\RuleData\HelplineEntries;
use App\Modules\Support\RuleData\HospitalEntries;
use App\Modules\Support\Support\DangerWords;
use App\Modules\Support\Support\NoticesHome;
use App\Modules\Support\Support\OpenComplaints;
use App\Modules\Support\Support\SharesHeldByComplaints;
use App\Modules\Support\Support\SupportDesk;
use App\Modules\Support\Support\WayToReview;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The Support module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group C (rules): the danger_signs, helplines and hospitals entry
 * handlers, tagged RuleSetService::ENTRY_HANDLERS (plan-WP-09 decision 19).
 */
final class SupportServiceProvider extends ServiceProvider
{
    private const array HANDLERS = [DangerSignEntries::class, HelplineEntries::class, HospitalEntries::class];

    public function boot(): void
    {
        Event::listen(AccountFrozenByOwner::class, OpenTaskForLockedOut::class);
        Event::listen(SettingChanged::class, ForgetAlarmPhones::class);
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (['web.php', 'console.php', 'admin.php', 'support-own.php', 'support-desk.php', 'complaints.php', 'reviews.php'] as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }

    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(NoticesHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(SupportDesk::class, DeskWork::TAG);
        $this->app->tag(ComplaintsCame::class, Number::TAG);
        foreach (array_keys(Stars::KINDS) as $kind) {
            $this->app->bind("support.number.{$kind}", static fn (): Stars => new Stars($kind));
            $this->app->tag("support.number.{$kind}", Number::TAG);
        }
        $this->app->tag(ComplaintsReport::class, Report::TAG);

        foreach (self::HANDLERS as $handler) {
            $this->app->singleton($handler);
        }
        $this->app->tag(self::HANDLERS, RuleSetService::ENTRY_HANDLERS);
        // plan-WP-15 decision 12: `reminders:run` asks every round of this tag.
        $this->app->tag([BookingReminders::class], ReminderRound::TAG);
        // plan-WP-15 decisions 8 and 9.
        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask): void {
            $ask->circle(Circle::Payer, fn (): MayStillHear => new LoginThatPaid);
            $ask->about('support_thread', fn (): StillTrue => new ThreadStillSays);
        });
        // Decision 7: a booking whose news reached nobody is called about.
        $this->app->afterResolving(FollowUps::class, fn (FollowUps $followUps, Application $app) => $followUps->call('booking', fn (): CallsInstead => $app->make(CallAboutBooking::class)));
        $this->app->singleton(DangerWords::class);
        // Decision 28 (plan-WP-13 decision 37): an open complaint holds the share of the doctor.
        $this->app->bind(EarningHolds::class, SharesHeldByComplaints::class);
        // plan-WP-16 decisions 29 and 33: it keeps the recording, and whoever handles it may hear it.
        $this->app->bind(ComplaintBasis::class, OpenComplaints::class);
        // Decisions 35 and 37: the page of a booking leads to them.
        $this->app->bind(ReviewDoor::class, WayToReview::class);
        // Decision 43.
        $this->app->tag([SupportSection::class], PersonDataRegistry::SECTIONS);
        $this->app->tag([SupportUses::class], UsesHealthRecord::TAG);
        $this->app->tag([OpenComplaintWarning::class], PersonDataRegistry::WARNINGS);
    }
}
