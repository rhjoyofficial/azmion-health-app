<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Areas\AreaTree;
use App\Core\Areas\PlainAreaTree;
use App\Core\Audit\AuditContext;
use App\Core\Audit\VerifyAuditSeals;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Auth\Contracts\InviteDoor;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Auth\Defaults\ClosedSignInGates;
use App\Core\Auth\Defaults\NeverFresh;
use App\Core\Auth\Defaults\NobodyActsFor;
use App\Core\Auth\Defaults\NobodySignedIn;
use App\Core\Auth\Defaults\NoConsultAccess;
use App\Core\Auth\Defaults\NoEmergencyAccess;
use App\Core\Auth\Defaults\NoPermissions;
use App\Core\Auth\Defaults\NoSentInvitations;
use App\Core\Auth\Defaults\NoShares;
use App\Core\Auth\HelpedLogin;
use App\Core\Auth\KindRoutedDisplayName;
use App\Core\Auth\NoInvites;
use App\Core\Database\NestedConcurrencyErrorDetector;
use App\Core\Database\PartitionsCommand;
use App\Core\DataRights\Defaults\NoBlockers;
use App\Core\DataRights\Defaults\NothingLive;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\Retention\Console\RunRetention;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\DoctorNow;
use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\EverybodyIsTheDoctor;
use App\Core\Directory\NoDoctorNow;
use App\Core\Directory\NoVideoDoctors;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Directory\VideoDoctors;
use App\Core\Documents\GotenbergPdfMaker;
use App\Core\Documents\PdfMaker;
use App\Core\Files\BucketDisks;
use App\Core\Files\FileStore;
use App\Core\Files\Scan\ClamdScanner;
use App\Core\Files\Scan\Scanner;
use App\Core\Files\Scan\ScannerProof;
use App\Core\Http\Middleware\CanAny;
use App\Core\Logging\FailedJobsWithoutValues;
use App\Core\Logging\HorizonJobsWithoutValues;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Console\EndOldMessages;
use App\Core\Notify\Console\RunMessages;
use App\Core\Notify\Console\RunReminders;
use App\Core\Notify\Contracts\PushSender;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\FollowUps;
use App\Core\Notify\NoPush;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\NoticeWords;
use App\Core\Notify\Notifier;
use App\Core\Notify\ReminderSources;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\People\Contracts\Households;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\People\Contracts\WayBack;
use App\Core\People\Defaults\EverybodyAlone;
use App\Core\People\Defaults\NobodyOff;
use App\Core\People\Defaults\NoWayBack;
use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\RuleSets\Defaults\NoNamedClinicians;
use App\Core\RuleSets\RuleSetService;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleResetCommand;
use App\Core\Sample\SampleSeedCommand;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\Checks\BilingualTextFilled;
use App\Core\Settings\Checks\BrandColoursPassContrast;
use App\Core\Settings\Checks\BrandColourTokenFormat;
use App\Core\Settings\Checks\BrandNameBnLength;
use App\Core\Settings\Checks\ClockTimes;
use App\Core\Settings\Checks\ConfidenceBandsOrdered;
use App\Core\Settings\Checks\ConsultWindowCoversFollowUp;
use App\Core\Settings\Checks\DeviceAccountsCoverFamily;
use App\Core\Settings\Checks\DoctorSignalNumbers;
use App\Core\Settings\Checks\DocumentIssuer;
use App\Core\Settings\Checks\DocumentNumberPrefixes;
use App\Core\Settings\Checks\IpOrCidrList;
use App\Core\Settings\Checks\LooksKeptAsLongAsTheRecord;
use App\Core\Settings\Checks\MobileIdleWithinMaxDays;
use App\Core\Settings\Checks\PaymentCheckPlan;
use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\Checks\QueueWaitAllowsThreeOffers;
use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\Checks\RealPatientsNeedEveryEraser;
use App\Core\Settings\Checks\RecordingFloorBelowVideoFloor;
use App\Core\Settings\Checks\ReplayBelowRecordingRetention;
use App\Core\Settings\Checks\RxCheckAddress;
use App\Core\Settings\Checks\SampleModeNeedsPublishedRules;
use App\Core\Settings\Checks\SemanticVersions;
use App\Core\Settings\Checks\SmsAmounts;
use App\Core\Settings\Checks\SmsByNotice;
use App\Core\Settings\Checks\TriageOnWhileHelpersOn;
use App\Core\Settings\Checks\UploadTargetBelowOriginal;
use App\Core\Settings\Checks\VideoRetentionWithinRecordings;
use App\Core\Settings\Contracts\SecondPerson;
use App\Core\Settings\NoSecondPerson;
use App\Core\Settings\SettingsService;
use App\Core\Settings\TransactionSettings;
use App\Core\Settings\Warnings\BrandNameSmsParts;
use App\Core\Settings\Warnings\InstantQueueRefundWarning;
use App\Core\Settings\Warnings\SignInLimitStricterWarning;
use App\Core\Settings\Warnings\SmsByNoticeCost;
use App\Core\Settings\Warnings\TokenValueWarning;
use App\Core\Time\Clock;
use App\Core\Time\SystemClock;
use App\Core\Ui\Contracts\AuditActorLabels;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\JobRepository;

/**
 * Wires the Core kit (WP-02). Each tool adds its own binding below, one block per tool, nothing else.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Time
        $this->app->singleton(Clock::class, SystemClock::class);

        // Database: DB::transaction($work, $attempts) also runs again a serialization failure (40001) raised inside a
        // nested transaction (WP-07 round 4; plan-WP-09 decision 4 needs the same); the framework's own detector loses
        // its SQLSTATE there.
        $this->app->singleton(ConcurrencyErrorDetector::class, NestedConcurrencyErrorDetector::class);

        // A failed job is written into its table and into what Horizon keeps past the log: with a safe error text (plan-WP-12, T11).
        $this->app->singleton(JobRepository::class, HorizonJobsWithoutValues::class);
        $this->app->extend('queue.failer', function (object $failer): object {
            $table = config('queue.failed.table');

            return $failer instanceof DatabaseUuidFailedJobProvider && is_string($table)
                ? new FailedJobsWithoutValues($this->app->make('db'), config()->string('queue.failed.database'), $table) : $failer;
        });

        // Documents: our own pages as PDFs (plan-WP-13 decision 36).
        $this->app->bind(PdfMaker::class, GotenbergPdfMaker::class);

        // Audit + access log: one context per request or job (scoped, so a queue worker never reuses the last job's).
        $this->app->scoped(AuditContext::class);

        // Settings + RuleSets: scoped (one per request or job), because each tracks its own uncommitted changes.
        // Modules add their spec/08 section 4 checks with $this->app->tag([...], SettingsService::CROSS_CHECKS).
        $this->app->scoped(SettingsService::class);
        // One for the process: it belongs to a connection and its open transaction, not to a request (see the class).
        $this->app->singleton(TransactionSettings::class);
        $this->app->scoped(RuleSetService::class);
        // plan-WP-09: modules add scope-picker readers with $this->app->tag([...], Settings\Contracts\ScopeTargets::TAG)
        // (read through Settings\ScopeTargetDirectory; none = no targets) and entry handlers with
        // $this->app->tag([...], RuleSetService::ENTRY_HANDLERS) (none for a kind = 404). Nobody is a named medical lead
        // until Foundation binds its reader (decision 15, fail closed).
        $this->app->singletonIf(NamedClinicians::class, NoNamedClinicians::class);
        // spec/08 section 4 checks (by number) and the value-format rules of single rows (plan-WP-05 decision 18).
        // Run in this order on save; the first problem refuses it. A format check comes before a check that reads
        // the same value (BrandColourTokenFormat before BrandColoursPassContrast).
        $this->app->tag([
            ReplayBelowRecordingRetention::class,      // 1
            VideoRetentionWithinRecordings::class,     // 2
            LooksKeptAsLongAsTheRecord::class,         // plan-WP-25 decision 7
            RecordingFloorBelowVideoFloor::class,      // plan-WP-16 decision 25
            ConsultWindowCoversFollowUp::class,        // 3
            QueueWaitAllowsThreeOffers::class,         // 4
            UploadTargetBelowOriginal::class,          // 5
            MobileIdleWithinMaxDays::class,            // 6
            DeviceAccountsCoverFamily::class,          // 7
            TriageOnWhileHelpersOn::class,             // 8
            SampleModeNeedsPublishedRules::class,      // 11
            RealPatientsNeedEveryEraser::class,
            BrandColourTokenFormat::class,
            BrandColoursPassContrast::class,           // 14
            BrandNameBnLength::class,
            PhoneFormat::class,
            BilingualTextFilled::class,
            IpOrCidrList::class,
            ClockTimes::class,
            AlarmPhones::class,
            SemanticVersions::class,
            DocumentNumberPrefixes::class,
            RxCheckAddress::class,
            DocumentIssuer::class,
            PaymentCheckPlan::class,
            DoctorSignalNumbers::class,
            ConfidenceBandsOrdered::class,
            RateLimitShape::class,
            SmsByNotice::class,
            SmsAmounts::class,
        ], SettingsService::CROSS_CHECKS);
        // The confirm dialog's warnings (plan-WP-09 decision 8): they warn, they never refuse a save.
        $this->app->tag([
            InstantQueueRefundWarning::class,          // check 9
            TokenValueWarning::class,                  // check 13
            SignInLimitStricterWarning::class,         // decision 52 (b)
            BrandNameSmsParts::class,                  // plan-WP-15 decision 5
            SmsByNoticeCost::class,                    // plan-WP-15 decision 10
        ], SettingsService::CONFIRM_WARNINGS);

        // BasePolicy: deny-all answers until WP-08 / WP-12 / WP-16 bind the real resolvers.
        // singletonIf, so a module's binding wins whichever provider registers first.
        $this->app->singletonIf(ActingForResolver::class, NobodyActsFor::class);
        $this->app->singletonIf(ConsultAccessResolver::class, NoConsultAccess::class);
        $this->app->singletonIf(ShareResolver::class, NoShares::class);
        $this->app->singletonIf(EmergencyAccessResolver::class, NoEmergencyAccess::class);

        // Person data (plan-WP-08 decisions 31 and 33): the default blocker and removal check answer "nothing", so
        // the two tags always resolve; WP-12 and WP-13 tag their own beside them.
        $this->app->tag([NoBlockers::class], PersonDataRegistry::BLOCKERS);
        $this->app->tag([NothingLive::class], PersonDataRegistry::REMOVAL_CHECKS);
        // What deletes after its time (plan-WP-25 decision 7): each module tags its rules.
        $this->app->bind(RetentionRules::class, function (Application $app): RetentionRules {
            /** @var list<RetentionRule> $rules */
            $rules = iterator_to_array($app->tagged(RetentionRule::TAG), false);

            return new RetentionRules($rules);
        });

        // When a health record is over: every module says what it knows about the use of it.
        $this->app->when(HealthRecordYears::class)->needs('$modules')->give(static fn (Application $app): array => iterator_to_array($app->tagged(UsesHealthRecord::TAG), false));

        $this->app->when(HealthRecordRule::class)->needs('$parts')->give(static fn (Application $app): array => iterator_to_array($app->tagged(HealthRecordPart::TAG), false));
        $this->app->tag([HealthRecordRule::class], RetentionRule::TAG);

        // The public read of doctors (shared base of WP-10 and WP-11; plan-WP-10 decision 27): no doctor is public
        // until the Doctors module binds its adapter. bindIf, so that binding wins whichever provider registers first.
        $this->app->bindIf(PublicDoctorDirectory::class, EmptyDoctorDirectory::class);
        $this->app->bindIf(DoctorNow::class, NoDoctorNow::class);
        // The two questions of the health videos about doctors (plan-WP-23 decisions 15 and 19), closed in the same way: no
        // doctor's video is shown, and nobody may decide about one.
        $this->app->bindIf(VideoDoctors::class, NoVideoDoctors::class);
        $this->app->bindIf(DoctorIdentityCheck::class, EverybodyIsTheDoctor::class);

        // Sign-in contracts (plan-WP-07 decision 25, R9): fail-closed answers until Foundation and Accounts bind the
        // real ones. Scoped where the real answer depends on the request (step-up freshness, the signed-in user).
        $this->app->bindIf(StepUpGate::class, NeverFresh::class);
        $this->app->bindIf(SecondPerson::class, NoSecondPerson::class);
        $this->app->singletonIf(PermissionLookup::class, NoPermissions::class);
        // Display names (shared base of WP-08 and WP-09, R9): ONE class behind both contracts, bound here and
        // nowhere else. A module adds its account kind with $this->app->tag([...], DisplayNamesForKind::TAG);
        // it never binds either contract. Fallbacks: the masked phone (pages), the short id (trails).
        $this->app->singleton(KindRoutedDisplayName::class);
        $this->app->bind(AccountDisplayName::class, KindRoutedDisplayName::class);
        $this->app->bind(AuditActorLabels::class, KindRoutedDisplayName::class);
        $this->app->singletonIf(SignInGates::class, ClosedSignInGates::class);
        $this->app->bindIf(InviteDoor::class, NoInvites::class);
        $this->app->bindIf(SentInvitations::class, NoSentInvitations::class);
        // plan-WP-08 decision 51: who is switched off is the Accounts module's answer.
        $this->app->bindIf(SwitchedOffPeople::class, NobodyOff::class);
        $this->app->bindIf(WayBack::class, NoWayBack::class);
        $this->app->bindIf(Households::class, EverybodyAlone::class);
        $this->app->bindIf(StillSignedIn::class, NobodySignedIn::class);
        $this->app->scoped(HelpedLogin::class);
        // The areas reader: straight from the table until WP-09 binds its cached reader in front.
        $this->app->singletonIf(AreaTree::class, PlainAreaTree::class);

        // SMS (plan-WP-07 decision 8, K6): no service in this build (SmsBinding: `SMS_GATEWAY`), so a code request
        // answers 503 and nothing is stored.
        $this->app->singletonIf(SmsGateway::class, NoSmsGateway::class);
        // Who may still hear a message, and is it still true (plan-WP-15): each module adds its answers where this is resolved.
        $this->app->singleton(AskAgain::class);
        $this->app->singleton(ReminderSources::class);
        $this->app->singleton(FollowUps::class);
        $this->app->afterResolving(AskAgain::class, fn (AskAgain $ask) => $ask->about('code', fn (): StillTrue => new NothingToAsk));

        // Scoped, because it reads settings through the scoped SettingsService. Push waits for the phone app (WP-30).
        $this->app->bindIf(PushSender::class, NoPush::class);
        $this->app->scoped(NoticeWords::class);
        $this->app->scoped(Notifier::class);

        // FileStore: scoped like the SettingsService it reads; keeps one S3 client per bucket for the request or job.
        $this->app->scoped(FileStore::class);
        $this->app->bind(Scanner::class, ClamdScanner::class);
        // One for each process: it remembers when the scanner last proved itself.
        $this->app->singleton(ScannerProof::class);

        // SampleMode: scoped like the SettingsService it reads. Modules add their sample data (WP-05 onward) with
        // $this->app->tag([...], SampleMode::DATA); sample:seed and sample:reset run them.
        $this->app->scoped(SampleMode::class);
    }

    public function boot(): void
    {
        // A bucket without a store must not show up with the first file of a patient (plan-WP-16 decision 27).
        BucketDisks::assertComplete();

        // The words of the notices are kept while a job runs, also when it breaks: JobAttempted comes in every case.
        Event::listen(JobProcessing::class, fn () => $this->app->make(NoticeWords::class)->jobBegins());
        Event::listen(JobAttempted::class, fn () => $this->app->make(NoticeWords::class)->jobEnds());

        // Route middleware of the kit (plan-WP-09 decision 46): `can_any:<k1>,<k2>` opens for any one of the keys.
        $this->app->make(Router::class)->aliasMiddleware('can_any', CanAny::class);

        // Audit + Partitions commands
        if ($this->app->runningInConsole()) {
            $this->commands([VerifyAuditSeals::class, PartitionsCommand::class, RunMessages::class, RunReminders::class, EndOldMessages::class, RunRetention::class]);
        }

        // SampleMode commands (artisan only, never HTTP: RT-07)
        if ($this->app->runningInConsole()) {
            $this->commands([SampleSeedCommand::class, SampleResetCommand::class]);
        }
        //
    }
}
