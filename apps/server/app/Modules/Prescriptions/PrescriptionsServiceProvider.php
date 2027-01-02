<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions;

use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\ReminderSource;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\ReminderSources;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Modules\Prescriptions\Console\DropDrafts;
use App\Modules\Prescriptions\Console\ImportMedicines;
use App\Modules\Prescriptions\Console\ImportPairs;
use App\Modules\Prescriptions\Console\PublishMedicines;
use App\Modules\Prescriptions\Console\VerifySeals;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Contracts\LockNotes;
use App\Modules\Prescriptions\DataRights\PrescriptionPapers;
use App\Modules\Prescriptions\DataRights\PrescriptionRecord;
use App\Modules\Prescriptions\DataRights\PrescriptionsSection;
use App\Modules\Prescriptions\DataRights\PrescriptionUses;
use App\Modules\Prescriptions\Defaults\CallRowFacts;
use App\Modules\Prescriptions\Defaults\NoNotesYet;
use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Prescriptions\Events\PrescriptionSigned;
use App\Modules\Prescriptions\Listeners\MakePaperOfSigned;
use App\Modules\Prescriptions\RuleData\MedicineRuleEntries;
use App\Modules\Prescriptions\Settings\RxNumbers;
use App\Modules\Prescriptions\Support\CourseReminders;
use App\Modules\Prescriptions\Support\MedicineTimes;
use App\Modules\Prescriptions\Support\PapersHome;
use App\Modules\Prescriptions\Support\PaperStillSays;
use App\Modules\Prescriptions\Support\PrescriptionNotices;
use App\Modules\Prescriptions\Support\UnsignedDesk;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The Prescriptions module's provider, created empty by the WP-09 lead in step 1 so that only one change touches
 * bootstrap/providers.php. Its owner in WP-09 is group C (rules): the medicine_rules entry handler, tagged
 * RuleSetService::ENTRY_HANDLERS (plan-WP-09 decision 19).
 */
final class PrescriptionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(PapersHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(UnsignedDesk::class, DeskWork::TAG);

        $this->app->singleton(MedicineRuleEntries::class);
        $this->app->tag([MedicineRuleEntries::class], RuleSetService::ENTRY_HANDLERS);
        // plan-WP-17 decision 41.
        $this->app->tag([RxNumbers::class], SettingsService::CROSS_CHECKS);
        // Stand-ins, only while nobody else has bound them: WP-16 owns the call, WP-19 the notes of the doctor.
        $this->app->singletonIf(CallFacts::class, CallRowFacts::class);
        $this->app->singletonIf(LockNotes::class, NoNotesYet::class);
    }

    public function boot(): void
    {
        $this->app->tag(PrescriptionsSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag(PrescriptionPapers::class, PersonDataRegistry::PAPERS);
        $this->app->tag([PrescriptionUses::class], UsesHealthRecord::TAG);
        $this->app->tag([PrescriptionRecord::class], HealthRecordPart::TAG);
        $this->app->afterResolving(AskAgain::class, static function (AskAgain $ask, Application $app): void {
            // What happened to a consult stays true, and so does a report that was sent or answered.
            $ask->about('consult', static fn (): StillTrue => new NothingToAsk);
            $ask->about('doctor_chat', static fn (): StillTrue => new NothingToAsk);
            // News about a prescription is asked again when its SMS leaves: is it still so, and may this login still read it?
            $ask->about(PrescriptionNotices::ABOUT, static fn (): StillTrue => $app->make(PaperStillSays::class));
            $ask->about(CourseReminders::REF, static fn (): StillTrue => $app->make(MedicineTimes::class));
            $ask->circle(Circle::SidePrescriptions, static fn (): MayStillHear => $app->make(PaperStillSays::class));
            $ask->circle(Circle::SideHiddenItem, static fn (): MayStillHear => $app->make(PaperStillSays::class, ['ofNote' => true]));
        });
        $this->app->afterResolving(ReminderSources::class, static fn (ReminderSources $sources, Application $app) => $sources->bind(CourseReminders::REF, static fn (): ReminderSource => $app->make(MedicineTimes::class)));
        // The paper is made as soon as something is signed (plan-WP-17 decision 30).
        Event::listen(PrescriptionSigned::class, MakePaperOfSigned::class);
        Event::listen(PrescriptionReplaced::class, MakePaperOfSigned::class);
        // Technical limits per account, no business values: the page saves two seconds after the last key, and nobody signs ten times a minute.
        foreach (['rx_draft' => 60, 'rx_write' => 10, 'rx_search' => 120, 'rx_pdf' => 30] as $name => $count) {
            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perMinute($count)->by($name.':'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }
        // A medicine is shown to a doctor now and then, never ten times an hour (plan-WP-17, "Routes").
        RateLimiter::for('rx_show', static fn (Request $request): Limit => Limit::perHour(10)->by('rx_show:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        if ($this->app->runningInConsole()) {
            $this->commands([ImportMedicines::class, PublishMedicines::class, ImportPairs::class, VerifySeals::class, DropDrafts::class]);
        }
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (['console.php', 'admin.php', 'app.php'] as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        Route::group([], __DIR__.'/routes/site.php');
    }
}
