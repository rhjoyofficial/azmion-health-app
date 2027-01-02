<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Auth\Contracts\OpenNumberMove;
use App\Core\Auth\Contracts\PickedPerson;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Desk\DeskWork;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\NotArrived;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\FollowUps;
use App\Core\People\Contracts\HeldPeople;
use App\Core\People\Contracts\Households;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\People\Contracts\WayBack;
use App\Core\Settings\SettingChanged;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Actions\Consent\DeletionOfWithdrawal;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Actions\DataRights\EraseAgain;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\DataRights\AccountUses;
use App\Modules\Accounts\DataRights\ProfileRecord;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Accounts\Http\Middleware\RequireIfMatch;
use App\Modules\Accounts\Listeners\MoveWaitShortened;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Policies\DataRightsRequestPolicy;
use App\Modules\Accounts\Policies\LegalHoldPolicy;
use App\Modules\Accounts\Policies\PhoneChangeRequestPolicy;
use App\Modules\Accounts\Settings\DeletionWaitWithinSecurityLog;
use App\Modules\Accounts\Settings\ExportLinkWithinRetention;
use App\Modules\Accounts\Support\AccountHome;
use App\Modules\Accounts\Support\AccountsDesk;
use App\Modules\Accounts\Support\AccountsSignInGates;
use App\Modules\Accounts\Support\AccountWayBack;
use App\Modules\Accounts\Support\Erasure\DeletionText;
use App\Modules\Accounts\Support\Erasure\UnhandledFiles;
use App\Modules\Accounts\Support\FamilyHouseholds;
use App\Modules\Accounts\Support\LegallyHeld;
use App\Modules\Accounts\Support\Moves\OwnNumberMove;
use App\Modules\Accounts\Support\OpenInvitationText;
use App\Modules\Accounts\Support\OpenMoveText;
use App\Modules\Accounts\Support\PatientDisplayNames;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\PersonPicker;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\Sections\CaregiverSection;
use App\Modules\Accounts\Support\Sections\ConsentSection;
use App\Modules\Accounts\Support\Sections\FamilySection;
use App\Modules\Accounts\Support\Sections\ProfileSection;
use App\Modules\Accounts\Support\Sections\RequestsSection;
use App\Modules\Accounts\Support\Sections\SecuritySection;
use App\Modules\Accounts\Support\SideStillHears;
use App\Modules\Accounts\Support\SwitchedOff;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M02 Accounts (plan-WP-07 decision 2): sign-up, the re-consent gate and the phone move. Answers the sign-in flow's
 * SignInGates (R9, replacing Core's fail-closed default; scoped because it reads the scoped SettingsService) and loads
 * the module's web and API route files. Accounts uses Foundation only through its Actions and the sign-in flow
 * (spec/01 section 3).
 */
final class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(AccountHome::class, HomePart::TAG);
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(AccountsDesk::class, DeskWork::TAG);

        $this->app->scoped(SignInGates::class, AccountsSignInGates::class);
        // plan-WP-08 decision 3: one class decides who may touch whose data, memoised for the request only. scoped(),
        // never singleton(), for PersonAccess and the two Core resolvers it answers, so no answer outlives its request
        // or job (BasePolicy takes the resolver from the container on every call).
        $this->app->scoped(PersonAccess::class);
        $this->app->scoped(ActingForResolver::class, fn (Application $app): PersonAccess => $app->make(PersonAccess::class));
        $this->app->scoped(ShareResolver::class, fn (Application $app): PersonAccess => $app->make(PersonAccess::class));
        // plan-WP-08 decision 51 (CR-28): who is switched off, for every module that acts for a person; and decision 3, the
        // plain facts of a person for the modules that may not use our models.
        $this->app->bind(SwitchedOffPeople::class, SwitchedOff::class);
        $this->app->bind(HeldPeople::class, LegallyHeld::class);
        // plan-WP-25 decision 14: after a restore the erased people are erased again.
        $this->app->tag([EraseAgain::class], ErasesAgain::TAG);
        $this->app->bind(Households::class, FamilyHouseholds::class);
        // plan-WP-15 decision 9: who stands on a person's side is asked again when a message leaves.
        $this->app->afterResolving(AskAgain::class, function (AskAgain $ask, Application $app): void {
            $ask->circle(Circle::Side, fn (): MayStillHear => new SideStillHears($app->make(PersonSide::class), Scope::Bookings));
            $ask->circle(Circle::SidePayments, fn (): MayStillHear => new SideStillHears($app->make(PersonSide::class), Scope::Payments));
            $ask->about('deletion', fn (): StillTrue => $app->make(DeletionText::class));
            $ask->shownTo('deletion', fn (): MayStillHear => $app->make(DeletionText::class));
            $ask->about('phone_move', fn (): StillTrue => new OpenMoveText);
            $ask->about('invitation', fn (): StillTrue => $app->make(OpenInvitationText::class));
        });
        $this->app->afterResolving(FollowUps::class, fn (FollowUps $followUps, Application $app) => $followUps->about('deletion', fn (): NotArrived => $app->make(DeletionText::class)));
        $this->app->bind(WayBack::class, AccountWayBack::class);
        $this->app->scoped(PersonFacts::class);
        // plan-WP-08 decision 2: the picked person of the patient website, for the bar and the home picker only.
        $this->app->bind(PickedPerson::class, PersonPicker::class);
        $this->app->bind(OpenNumberMove::class, OwnNumberMove::class);
        // Review RW8AF, F1: the lock of an account ends the invitations it has sent.
        $this->app->bind(SentInvitations::class, EndSentInvitations::class);
        // plan-WP-08 decision 47: an export link never outlives its file; decision 51: the security log covers a deletion's wait.
        $this->app->tag([ExportLinkWithinRetention::class, DeletionWaitWithinSecurityLog::class], SettingsService::CROSS_CHECKS);
        // WP-08 group C (consent), plan-WP-08 decision 24: withdrawing the required tick opens a deletion request, or
        // leaves the open one as it is, in the same transaction; giving it back takes back only what a withdrawal opened.
        $this->app->bind(DeletionOnWithdrawal::class, DeletionOfWithdrawal::class);
        // WP-08 group D1 (rights), plan-WP-08 decisions 30 and 31: what the platform holds about a person, part by part.
        $this->app->tag([
            CaregiverSection::class, ConsentSection::class, FamilySection::class, ProfileSection::class, RequestsSection::class, SecuritySection::class,
        ], PersonDataRegistry::SECTIONS);
        $this->app->tag([AccountUses::class], UsesHealthRecord::TAG);
        $this->app->tag([ProfileRecord::class], HealthRecordPart::TAG);
        // plan-WP-18, "Step 0: for the lead", point 2: a file of the person that no built part deletes stops the deletion.
        $this->app->tag([UnhandledFiles::class], PersonDataRegistry::BLOCKERS);

        // Group B (access), plan-WP-08 decision 45: the names of patient accounts, for Core's display-name contracts.
        $this->app->singleton(PatientDisplayNames::class);
        $this->app->tag([PatientDisplayNames::class], DisplayNamesForKind::TAG);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('consent-current', EnsureConsentCurrent::class);
        // plan-WP-08 decision 8: the 428 of a versioned write sent without If-Match (three API routes only).
        $this->app->make(Router::class)->aliasMiddleware('if-match', RequireIfMatch::class);
        // plan-WP-08 decisions 2, 4 and 40: `{person}` is bound only through PersonAccess, under the scope the route names.
        $this->app->make(Router::class)->aliasMiddleware('person', BindPerson::class);

        // WP-08 group D1 (rights): who reaches a request of the data rights queue (decision 35), and who holds (decision 34).
        Gate::policy(DataRightsRequest::class, DataRightsRequestPolicy::class);
        Gate::policy(LegalHold::class, LegalHoldPolicy::class);
        // Group B (access), plan-WP-08 decision 18: every module's list of a person's items asks this, `->withoutHiddenFor($viewer, $personId)`.
        PrivacyFilter::registerScope();
        // Review RW8D2, L-6: a wait of a number move under a day is told to every admin.
        Event::listen(SettingChanged::class, MoveWaitShortened::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
        // plan-WP-08 group D2: the admin pages of the module (web routes; there is no admin API) and the policy of a number move.
        Gate::policy(PhoneChangeRequest::class, PhoneChangeRequestPolicy::class);
        Route::middleware('web')->group(__DIR__.'/routes/admin.php');
    }
}
