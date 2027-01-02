<?php

declare(strict_types=1);

namespace App\Modules\Calls;

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Reports\Number;
use App\Core\Reports\Report;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Contracts\RecordingOfComplaint;
use App\Modules\Calls\Contracts\ServesConsult;
use App\Modules\Calls\Contracts\WindowIsOver;
use App\Modules\Calls\DataRights\CallRecord;
use App\Modules\Calls\DataRights\CallSection;
use App\Modules\Calls\DataRights\CallUses;
use App\Modules\Calls\DataRights\OpenCallBlocker;
use App\Modules\Calls\Events\ConsultCallEnded;
use App\Modules\Calls\Listeners\SumUpEndedCall;
use App\Modules\Calls\Numbers\ConsultNumber;
use App\Modules\Calls\Reports\ConsultsReport;
use App\Modules\Calls\Retention\OldCallQuality;
use App\Modules\Calls\Retention\OldRecordingViews;
use App\Modules\Calls\Support\CallTablePresence;
use App\Modules\Calls\Support\ConsultsDesk;
use App\Modules\Calls\Support\DoctorOfConsult;
use App\Modules\Calls\Support\DoorOfComplaint;
use App\Modules\Calls\Support\DropStillOpen;
use App\Modules\Calls\Support\InviteStillOpen;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\LiveKit\LiveKitRecorder;
use App\Modules\Calls\Support\LiveKit\LiveKitServer;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\OwnSides;
use App\Modules\Calls\Support\RecordingsPast;
use App\Modules\Calls\Support\RingStillRings;
use App\Modules\Calls\Support\RingStillShown;
use App\Modules\Calls\Support\WayToCall;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The Calls module (plan-WP-16): the call server behind one door, its routes, and what it answers for the other modules. */
final class CallsServiceProvider extends ServiceProvider
{
    private const array WEB = ['web-room.php', 'web-beside.php', 'console-room.php', 'console-beside.php', 'admin.php', 'web-recordings.php', 'web-recording-rules.php', 'hw-call.php'];

    public function register(): void
    {
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(ConsultsDesk::class, DeskWork::TAG);
        $this->app->tag(ConsultsReport::class, Report::TAG);
        foreach (array_keys(ConsultNumber::KINDS) as $kind) {
            $this->app->bind("calls.number.{$kind}", static fn (): ConsultNumber => new ConsultNumber($kind));
            $this->app->tag("calls.number.{$kind}", Number::TAG);
        }

        // Who was there, for the no-show rule of Booking; whose doctor reads a person, for every policy (RL-01).
        $this->app->bind(CallPresence::class, CallTablePresence::class);
        $this->app->bind(CallDoor::class, WayToCall::class);
        $this->app->bind(WindowIsOver::class, RecordingsPast::class);
        $this->app->bind(OwnConsults::class, OwnSides::class);
        $this->app->bind(RecordingOfComplaint::class, DoorOfComplaint::class);
        $this->app->bind(ConsultAccessResolver::class, DoctorOfConsult::class);
        // The same class, so that "reads the person" and "serves the consult" are one rule.
        $this->app->bind(ServesConsult::class, DoctorOfConsult::class);
        $this->app->tag(CallSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag([CallUses::class], UsesHealthRecord::TAG);
        $this->app->tag([CallRecord::class], HealthRecordPart::TAG);
        $this->app->tag([OldCallQuality::class, OldRecordingViews::class], RetentionRule::TAG);
        $this->app->tag(OpenCallBlocker::class, PersonDataRegistry::BLOCKERS);
        // plan-WP-15 decision 13: asked again when the SMS of a ring leaves.
        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask, Application $app): void {
            $ask->about('ring', fn (): StillTrue => $app->make(RingStillRings::class));
            $ask->about('call_drop', fn (): StillTrue => new DropStillOpen);
            $ask->about('call_invite', fn (): StillTrue => $app->make(InviteStillOpen::class));
            $ask->shownTo('ring', fn (): MayStillHear => $app->make(RingStillShown::class));
        });
        $this->app->singleton(CallToken::class, fn (Application $app): CallToken => new CallToken(
            $app->make(Clock::class), config()->string('services.livekit.key'), config()->string('services.livekit.secret'),
        ));
        $this->app->bind(CallServer::class, fn (Application $app): CallServer => new LiveKitServer(
            $app->make(CallToken::class), $app->make(SettingsService::class), $app->make(Clock::class),
            config()->string('services.livekit.url'), config()->string('services.livekit.metrics_url'),
        ));
        $this->app->bind(Recorder::class, fn (Application $app): Recorder => new LiveKitRecorder($app->make(CallToken::class), config()->string('services.livekit.url')));
    }

    public function boot(): void
    {
        Event::listen(ConsultCallEnded::class, SumUpEndedCall::class);
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (self::WEB as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        // The call server: no session and no form token, a signature instead.
        Route::group([], __DIR__.'/routes/webhooks.php');
    }
}
