<?php

declare(strict_types=1);

namespace App\Modules\AI;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\AI\Actions\Brief\ShowBrief;
use App\Modules\AI\Contracts\AidsOfCase;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\DataRights\AiDraftsSection;
use App\Modules\AI\DataRights\ChatsSection;
use App\Modules\AI\DataRights\HelperUses;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Listeners\FollowTheCall;
use App\Modules\AI\Listeners\FollowTheVisit;
use App\Modules\AI\RuleData\HelperTopicEntries;
use App\Modules\AI\RuleData\MedicineExplanationEntries;
use App\Modules\AI\Settings\AdapterIsActiveVendor;
use App\Modules\AI\Settings\VendorModeIsTheCeiling;
use App\Modules\AI\Support\HearsCalls;
use App\Modules\AI\Support\Helper\HelperHome;
use App\Modules\AI\Support\LinkOfCase;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\AI\Work\EvaluationWork;
use App\Modules\AI\Work\TopicWork;
use App\Modules\AI\Work\TrackWork;
use App\Modules\AI\Work\TriageWork;
use App\Modules\AI\Work\VoiceNoteWork;
use App\Modules\Booking\Contracts\VisitBrief;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Events\VisitWordsPurged;
use App\Modules\Calls\Contracts\AiInCall;
use App\Modules\Calls\Events\ConsentTakenBack;
use App\Modules\Calls\Events\RecordingFinished;
use App\Modules\Calls\Events\RecordingPieceSealed;
use App\Modules\Prescriptions\Events\ConsultClosed;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** M12 AI: its save check on the settings (the adapter names an active vendor), and the kinds of work the AI can be asked for. */
final class AIServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WP-26: what this module has to say on the home page of a patient.
        $this->app->tag(HelperHome::class, HomePart::TAG);
        $this->app->tag([AdapterIsActiveVendor::class, VendorModeIsTheCeiling::class], SettingsService::CROSS_CHECKS);
        $this->app->bind(VisitBrief::class, ShowBrief::class);
        $this->app->bind(AiInCall::class, HearsCalls::class);
        $this->app->bind(AidsOfCase::class, LinkOfCase::class);
        $this->app->tag([AiDraftsSection::class, ChatsSection::class], PersonDataRegistry::SECTIONS);
        $this->app->tag([HelperUses::class], UsesHealthRecord::TAG);
        $this->app->singleton(HelperTopicEntries::class);
        $this->app->singleton(MedicineExplanationEntries::class);
        $this->app->tag([HelperTopicEntries::class, MedicineExplanationEntries::class], RuleSetService::ENTRY_HANDLERS);
        $this->app->tag([VoiceNoteWork::class, BriefWork::class, TrackWork::class, TriageWork::class, TopicWork::class, EvaluationWork::class], AiWork::TAG);
        foreach (AiKind::drafts() as $kind) {
            $this->app->bind("ai.work.{$kind->value}", fn (Application $app): ConsultDraftWork => $app->make(ConsultDraftWork::class, ['kind' => $kind]));
            $this->app->tag("ai.work.{$kind->value}", AiWork::TAG);
        }
    }

    public function boot(): void
    {
        // Before the next line: what is old goes first.
        Event::listen([VisitWordsChanged::class, VisitWordsPurged::class], [FollowTheVisit::class, 'words']);
        Event::listen([BookingConfirmed::class, BookingMoved::class, BookingCancelled::class, VisitWordsChanged::class], [FollowTheVisit::class, 'visit']);
        Event::listen(AiListeningChanged::class, [FollowTheVisit::class, 'listening']);
        Event::listen(RecordingPieceSealed::class, [FollowTheCall::class, 'piece']);
        Event::listen(RecordingFinished::class, [FollowTheCall::class, 'finished']);
        Event::listen(ConsentTakenBack::class, [FollowTheCall::class, 'takenBack']);
        Event::listen(ConsultClosed::class, [FollowTheCall::class, 'closed']);
        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/admin.php');
            Route::middleware('web')->group(__DIR__.'/routes/helper.php');
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
            Route::middleware('web')->group(__DIR__.'/routes/console-ai.php');
        }
    }
}
